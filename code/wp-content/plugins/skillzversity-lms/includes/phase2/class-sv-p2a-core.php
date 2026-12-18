<?php
/**
 * Phase 2 (Workstream A) core: DB install, tag taxonomy, enrollment
 * capacity + waitlist enforcement, course meta boxes, shared helpers.
 *
 * Loader: require this file, then call SV_P2A_Core::register().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2A_Core {

	const DB_VERSION = '1.0.0';
	const TAG_TAXONOMY = 'sv_course_tag';

	/** Sources that bypass the per-course enrollment cap (already paid / admin action). */
	const CAP_BYPASS_SOURCES = array( 'admin', 'woocommerce', 'subscription', 'bundle', 'waitlist_promote' );

	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( 'init', array( __CLASS__, 'register_tag_taxonomy' ) );
		add_filter( 'sv_lms_pre_enroll', array( __CLASS__, 'pre_enroll_cap_check' ), 10, 4 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ), 20 );
		add_action( 'save_post_sv_course', array( __CLASS__, 'save_course_meta' ), 20, 2 );
		add_action( 'updated_post_meta', array( __CLASS__, 'bust_product_cache' ), 10, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'bust_product_cache' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'bust_product_cache' ), 10, 3 );
	}

	// ---------------------------------------------------------------------
	// DB install
	// ---------------------------------------------------------------------

	public static function maybe_install() {
		if ( get_option( 'sv_p2a_db_version' ) === self::DB_VERSION ) {
			return;
		}
		self::install();
		update_option( 'sv_p2a_db_version', self::DB_VERSION );
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$subs = SV_DB::table( 'subscriptions' );
		$wait = SV_DB::table( 'waitlist' );
		$enr  = SV_DB::table( 'enrollments' );

		dbDelta( "CREATE TABLE {$subs} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			plan_id BIGINT UNSIGNED NOT NULL,
			order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			starts_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at DATETIME NOT NULL,
			reminder_3d_sent TINYINT(1) NOT NULL DEFAULT 0,
			reminder_0d_sent TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY user_id (user_id),
			KEY plan_id (plan_id),
			KEY status_expires (status, expires_at),
			KEY order_id (order_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$wait} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'waiting',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			promoted_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_course (user_id, course_id),
			KEY course_status (course_id, status),
			KEY user_id (user_id)
		) {$charset};" );

		// Additive columns on the existing enrollments table (dbDelta adds
		// missing columns/indexes; existing rows keep source='manual').
		dbDelta( "CREATE TABLE {$enr} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			course_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			source VARCHAR(30) NOT NULL DEFAULT 'manual',
			enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at DATETIME NULL,
			completed_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_course (user_id, course_id),
			KEY course_id (course_id),
			KEY status (status),
			KEY source (source),
			KEY expires_at (expires_at)
		) {$charset};" );
	}

	// ---------------------------------------------------------------------
	// Taxonomy
	// ---------------------------------------------------------------------

	public static function register_tag_taxonomy() {
		if ( taxonomy_exists( self::TAG_TAXONOMY ) ) {
			return;
		}
		register_taxonomy( self::TAG_TAXONOMY, array( 'sv_course' ), array(
			'labels'            => array(
				'name'          => __( 'Course Tags', 'skillzversity-lms' ),
				'singular_name' => __( 'Course Tag', 'skillzversity-lms' ),
				'menu_name'     => __( 'Tags', 'skillzversity-lms' ),
			),
			'hierarchical'      => false,
			'public'            => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'show_in_menu'      => false,
			'meta_box_cb'       => false, // Replaced by the combined P2 meta box.
			'capabilities'      => array(
				'manage_terms' => 'sv_manage_courses',
				'edit_terms'   => 'sv_manage_courses',
				'delete_terms' => 'sv_manage_courses',
				'assign_terms' => 'sv_manage_courses',
			),
			'rewrite'           => array( 'slug' => 'course-tag', 'with_front' => false ),
		) );
	}

	// ---------------------------------------------------------------------
	// Capacity + waitlist
	// ---------------------------------------------------------------------

	public static function enrollment_cap( $course_id ) {
		return max( 0, (int) get_post_meta( $course_id, '_sv_enrollment_cap', true ) );
	}

	public static function waitlist_enabled( $course_id ) {
		return (bool) get_post_meta( $course_id, '_sv_waitlist_enabled', true );
	}

	/** Active (non-expired) enrollment count for cap checks. */
	public static function active_enrollment_count( $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE course_id = %d AND (expires_at IS NULL OR expires_at > %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id,
			current_time( 'mysql' )
		) );
	}

	public static function is_full( $course_id ) {
		$cap = self::enrollment_cap( $course_id );
		return $cap > 0 && self::active_enrollment_count( $course_id ) >= $cap;
	}

	/**
	 * Hooked to sv_lms_pre_enroll (applied in SV_Enrollment::enroll).
	 * Return null to allow, WP_Error to block.
	 *
	 * @return null|WP_Error
	 */
	public static function pre_enroll_cap_check( $pre, $user_id, $course_id, $source = 'manual' ) {
		if ( $pre instanceof WP_Error ) {
			return $pre;
		}
		if ( in_array( $source, self::CAP_BYPASS_SOURCES, true ) ) {
			return null;
		}
		if ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return null;
		}
		if ( ! self::is_full( $course_id ) ) {
			return null;
		}
		if ( self::waitlist_enabled( $course_id ) ) {
			self::add_to_waitlist( $user_id, $course_id );
			return new WP_Error( 'sv_waitlisted', __( 'This course is full. You have been added to the waitlist and we will email you when a seat opens.', 'skillzversity-lms' ) );
		}
		return new WP_Error( 'sv_course_full', __( 'This course is full and enrollment is closed.', 'skillzversity-lms' ) );
	}

	/** @return int waitlist row id (0 on failure) */
	public static function add_to_waitlist( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'waitlist' );
		$existing = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $course_id
		) );
		if ( $existing ) {
			$wpdb->update( $table, array( 'status' => 'waiting', 'promoted_at' => null ), array( 'id' => (int) $existing ), array( '%s', '%s' ), array( '%d' ) );
			return (int) $existing;
		}
		$ok = $wpdb->insert( $table, array(
			'user_id'    => (int) $user_id,
			'course_id'  => (int) $course_id,
			'status'     => 'waiting',
			'created_at' => current_time( 'mysql' ),
		), array( '%d', '%d', '%s', '%s' ) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function waitlist_count( $course_id, $status = 'waiting' ) {
		global $wpdb;
		$table = SV_DB::table( 'waitlist' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE course_id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id,
			$status
		) );
	}

	/** @return object[] */
	public static function waitlist_rows( $course_id = 0, $status = 'waiting', $limit = 100, $offset = 0 ) {
		global $wpdb;
		$table = SV_DB::table( 'waitlist' );
		if ( $course_id ) {
			return $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$table} WHERE course_id = %d AND status = %s ORDER BY created_at ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $course_id, $status, (int) $limit, (int) $offset
			) );
		}
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE status = %s ORDER BY created_at ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$status, (int) $limit, (int) $offset
		) );
	}

	/** Promote a waitlist entry: enroll (bypasses cap), mark promoted, email the student. */
	public static function promote_waitlist( $waitlist_id ) {
		global $wpdb;
		$table = SV_DB::table( 'waitlist' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $waitlist_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return new WP_Error( 'sv_waitlist_missing', __( 'Waitlist entry not found.', 'skillzversity-lms' ) );
		}
		$result = SV_Enrollment::enroll( (int) $row->user_id, (int) $row->course_id, 'waitlist_promote' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$wpdb->update( $table, array( 'status' => 'promoted', 'promoted_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row->id ), array( '%s', '%s' ), array( '%d' ) );
		$user = get_userdata( (int) $row->user_id );
		if ( $user ) {
			self::send_mail(
				$user->user_email,
				sprintf( __( 'A seat opened in %s', 'skillzversity-lms' ), get_the_title( $row->course_id ) ),
				sprintf(
					__( "Hi %s,\n\nGood news — a seat opened up and you are now enrolled in \"%s\".\n\nStart learning: %s\n\n— Skillzversity", 'skillzversity-lms' ),
					$user->display_name,
					get_the_title( $row->course_id ),
					SV_LMS::learn_url( (int) $row->course_id )
				)
			);
		}
		return true;
	}

	public static function remove_waitlist( $waitlist_id ) {
		global $wpdb;
		$table = SV_DB::table( 'waitlist' );
		return (bool) $wpdb->update( $table, array( 'status' => 'removed' ), array( 'id' => (int) $waitlist_id ), array( '%s' ), array( '%d' ) );
	}

	// ---------------------------------------------------------------------
	// Enrollment helpers (expiry-aware)
	// ---------------------------------------------------------------------

	/**
	 * Enroll with a time-boxed expiry (subscriptions). A permanent
	 * enrollment (expires_at NULL) is never downgraded; an existing
	 * time-boxed enrollment is extended to the later expiry.
	 *
	 * @return true|WP_Error
	 */
	public static function enroll_with_expiry( $user_id, $course_id, $source, $expires_at ) {
		$existing = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( $existing ) {
			if ( ! empty( $existing->expires_at ) && strtotime( $expires_at ) > strtotime( $existing->expires_at ) ) {
				global $wpdb;
				$wpdb->update(
					SV_DB::table( 'enrollments' ),
					array( 'expires_at' => $expires_at, 'source' => $source ),
					array( 'id' => (int) $existing->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			}
			return true;
		}
		$result = SV_Enrollment::enroll( $user_id, $course_id, $source );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		global $wpdb;
		$wpdb->update(
			SV_DB::table( 'enrollments' ),
			array( 'expires_at' => $expires_at ),
			array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ),
			array( '%s' ),
			array( '%d', '%d' )
		);
		return true;
	}

	/** Delete a student's progress rows for a course and un-complete the enrollment. Quiz attempts are kept. */
	public static function reset_progress( $user_id, $course_id ) {
		global $wpdb;
		$wpdb->delete( SV_DB::table( 'progress' ), array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ), array( '%d', '%d' ) );
		$wpdb->update(
			SV_DB::table( 'enrollments' ),
			array( 'status' => 'active', 'completed_at' => null ),
			array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);
		return true;
	}

	// ---------------------------------------------------------------------
	// Product linkage helpers
	// ---------------------------------------------------------------------

	public static function bust_product_cache( $meta_id, $post_id, $meta_key ) {
		if ( in_array( $meta_key, array( '_sv_product_id', '_sv_course_id', '_sv_plan_id', '_sv_bundle_id' ), true ) ) {
			delete_transient( 'sv_p2_course_product_ids' );
			delete_transient( 'sv_p2_lms_product_ids' );
			delete_transient( 'sv_p2_course_order_count' );
		}
	}

	/** @return int[] Woo product IDs linked to courses. */
	public static function course_product_ids() {
		$cached = get_transient( 'sv_p2_course_product_ids' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$ids = $wpdb->get_col(
			"SELECT DISTINCT CAST(pm.meta_value AS UNSIGNED) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_sv_product_id' AND p.post_type = 'sv_course' AND pm.meta_value <> '' AND pm.meta_value <> '0'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		set_transient( 'sv_p2_course_product_ids', $ids, 15 * MINUTE_IN_SECONDS );
		return $ids;
	}

	/** @return int[] All LMS commerce product IDs: courses + plans + bundles. */
	public static function lms_product_ids() {
		$cached = get_transient( 'sv_p2_lms_product_ids' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$extra = $wpdb->get_col(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_sv_plan_id','_sv_bundle_id')" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$ids = array_values( array_unique( array_merge( self::course_product_ids(), array_map( 'intval', (array) $extra ) ) ) );
		set_transient( 'sv_p2_lms_product_ids', $ids, 15 * MINUTE_IN_SECONDS );
		return $ids;
	}

	/** @return WP_Post[] published courses, title order. */
	public static function all_courses( $status = 'publish' ) {
		return get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => $status,
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
	}

	/** Create or sync a virtual Woo product for a plan/bundle. Returns product ID or 0. */
	public static function sync_product( $existing_product_id, $name, $price, $meta_key, $meta_value ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return 0;
		}
		$product = $existing_product_id ? wc_get_product( (int) $existing_product_id ) : null;
		if ( ! $product ) {
			$product = new WC_Product_Simple();
		}
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->set_virtual( true );
		$product->set_downloadable( false );
		$product->set_regular_price( (string) max( 0, (float) $price ) );
		$product->set_price( (string) max( 0, (float) $price ) );
		$product->set_catalog_visibility( 'visible' );
		$product_id = $product->save();
		if ( $product_id ) {
			update_post_meta( $product_id, $meta_key, (int) $meta_value );
			self::bust_product_cache( 0, $product_id, $meta_key );
		}
		return (int) $product_id;
	}

	public static function buy_url( $product_id ) {
		if ( ! $product_id || ! function_exists( 'wc_get_cart_url' ) ) {
			return '';
		}
		return add_query_arg( 'add-to-cart', (int) $product_id, wc_get_cart_url() );
	}

	// ---------------------------------------------------------------------
	// Mail
	// ---------------------------------------------------------------------

	public static function send_mail( $to, $subject, $body ) {
		$from_email = apply_filters( 'sv_lms_mail_from', get_option( 'admin_email' ) );
		$from_name  = apply_filters( 'sv_lms_mail_from_name', get_bloginfo( 'name' ) );
		$email_cb = static function () use ( $from_email ) { return $from_email; };
		$name_cb  = static function () use ( $from_name ) { return $from_name; };
		add_filter( 'wp_mail_from', $email_cb );
		add_filter( 'wp_mail_from_name', $name_cb );
		$sent = wp_mail( $to, $subject, $body );
		remove_filter( 'wp_mail_from', $email_cb );
		remove_filter( 'wp_mail_from_name', $name_cb );
		return $sent;
	}

	// ---------------------------------------------------------------------
	// Course meta boxes: categories/tags bulk-assign + capacity
	// ---------------------------------------------------------------------

	public static function meta_boxes() {
		remove_meta_box( 'sv_course_categorydiv', 'sv_course', 'side' );
		remove_meta_box( 'tagsdiv-' . self::TAG_TAXONOMY, 'sv_course', 'side' );
		add_meta_box( 'sv_p2_taxonomies', __( 'Categories & Tags', 'skillzversity-lms' ), array( __CLASS__, 'taxonomy_box' ), 'sv_course', 'side', 'default' );
		add_meta_box( 'sv_p2_capacity', __( 'Enrollment Capacity', 'skillzversity-lms' ), array( __CLASS__, 'capacity_box' ), 'sv_course', 'side', 'default' );
	}

	public static function taxonomy_box( $post ) {
		wp_nonce_field( 'sv_p2_course_meta', 'sv_p2_course_nonce' );
		$categories = get_terms( array( 'taxonomy' => 'sv_course_category', 'hide_empty' => false, 'orderby' => 'name' ) );
		$tags       = get_terms( array( 'taxonomy' => self::TAG_TAXONOMY, 'hide_empty' => false, 'orderby' => 'name' ) );
		$assigned_cats = wp_get_object_terms( $post->ID, 'sv_course_category', array( 'fields' => 'ids' ) );
		$assigned_tags = wp_get_object_terms( $post->ID, self::TAG_TAXONOMY, array( 'fields' => 'ids' ) );
		?>
		<p><strong><?php esc_html_e( 'Categories', 'skillzversity-lms' ); ?></strong></p>
		<div style="max-height:180px;overflow:auto;border:1px solid #dcdcde;padding:6px;">
			<?php if ( empty( $categories ) || is_wp_error( $categories ) ) : ?>
				<p><?php esc_html_e( 'No categories yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<?php foreach ( $categories as $term ) : ?>
					<label style="display:block;"><input type="checkbox" name="sv_p2_categories[]" value="<?php echo esc_attr( $term->term_id ); ?>" <?php checked( in_array( (int) $term->term_id, array_map( 'intval', (array) $assigned_cats ), true ) ); ?>> <?php echo esc_html( $term->name ); ?></label>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<p><strong><?php esc_html_e( 'Tags', 'skillzversity-lms' ); ?></strong></p>
		<div style="max-height:140px;overflow:auto;border:1px solid #dcdcde;padding:6px;">
			<?php if ( empty( $tags ) || is_wp_error( $tags ) ) : ?>
				<p><?php esc_html_e( 'No tags yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<?php foreach ( $tags as $term ) : ?>
					<label style="display:block;"><input type="checkbox" name="sv_p2_tags[]" value="<?php echo esc_attr( $term->term_id ); ?>" <?php checked( in_array( (int) $term->term_id, array_map( 'intval', (array) $assigned_tags ), true ) ); ?>> <?php echo esc_html( $term->name ); ?></label>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<p><label><?php esc_html_e( 'Add new tags (comma-separated)', 'skillzversity-lms' ); ?><br><input type="text" name="sv_p2_new_tags" class="widefat" placeholder="<?php esc_attr_e( 'e.g. beginner, excel, certificate', 'skillzversity-lms' ); ?>"></label></p>
		<p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-categories' ) ); ?>"><?php esc_html_e( 'Manage categories', 'skillzversity-lms' ); ?></a> ·
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-tags' ) ); ?>"><?php esc_html_e( 'Manage tags', 'skillzversity-lms' ); ?></a>
		</p>
		<?php
	}

	public static function capacity_box( $post ) {
		$cap = self::enrollment_cap( $post->ID );
		$wait = self::waitlist_enabled( $post->ID );
		?>
		<p><label><?php esc_html_e( 'Enrollment cap (0 = unlimited)', 'skillzversity-lms' ); ?><br>
		<input type="number" min="0" step="1" name="sv_p2_cap" value="<?php echo esc_attr( $cap ); ?>" class="small-text"></label></p>
		<p><label><input type="checkbox" name="sv_p2_waitlist" value="1" <?php checked( $wait ); ?>> <?php esc_html_e( 'Enable waitlist when full', 'skillzversity-lms' ); ?></label></p>
		<p><?php echo esc_html( sprintf( __( 'Currently enrolled: %1$d · Waiting: %2$d', 'skillzversity-lms' ), self::active_enrollment_count( $post->ID ), self::waitlist_count( $post->ID ) ) ); ?></p>
		<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-enrollments&tab=waitlist&course_id=' . (int) $post->ID ) ); ?>"><?php esc_html_e( 'View waitlist', 'skillzversity-lms' ); ?></a></p>
		<?php
	}

	public static function save_course_meta( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['sv_p2_course_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_p2_course_nonce'] ) ), 'sv_p2_course_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$cats = isset( $_POST['sv_p2_categories'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['sv_p2_categories'] ) ) : array();
		wp_set_object_terms( $post_id, $cats, 'sv_course_category', false );

		$tags = isset( $_POST['sv_p2_tags'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['sv_p2_tags'] ) ) : array();
		$new_tags = isset( $_POST['sv_p2_new_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_p2_new_tags'] ) ) : '';
		if ( $new_tags !== '' ) {
			foreach ( array_filter( array_map( 'trim', explode( ',', $new_tags ) ) ) as $name ) {
				$term = wp_insert_term( $name, self::TAG_TAXONOMY );
				if ( ! is_wp_error( $term ) ) {
					$tags[] = (int) $term['term_id'];
				} elseif ( ! empty( $term->error_data['term_exists'] ) ) {
					$tags[] = (int) $term->error_data['term_exists'];
				}
			}
		}
		wp_set_object_terms( $post_id, array_values( array_unique( $tags ) ), self::TAG_TAXONOMY, false );

		$cap = isset( $_POST['sv_p2_cap'] ) ? absint( $_POST['sv_p2_cap'] ) : 0;
		update_post_meta( $post_id, '_sv_enrollment_cap', $cap );
		update_post_meta( $post_id, '_sv_waitlist_enabled', isset( $_POST['sv_p2_waitlist'] ) ? 1 : 0 );
	}

	// ---------------------------------------------------------------------
	// Admin UI helpers
	// ---------------------------------------------------------------------

	public static function notice_from_query() {
		if ( isset( $_GET['sv_p2_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type = isset( $_GET['sv_p2_type'] ) && $_GET['sv_p2_type'] === 'error' ? 'error' : 'success'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['sv_p2_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	public static function redirect_with_msg( $page, $msg, $type = 'success', $extra = array() ) {
		$args = array_merge( array( 'page' => $page, 'sv_p2_msg' => rawurlencode( $msg ), 'sv_p2_type' => $type ), $extra );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function pagination( $page_slug, $paged, $total_pages, $extra = array() ) {
		if ( $total_pages <= 1 ) {
			return;
		}
		echo '<div class="tablenav"><div class="tablenav-pages">';
		if ( $paged > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( array( 'page' => $page_slug, 'paged' => $paged - 1 ), $extra ), admin_url( 'admin.php' ) ) ) . '">‹ ' . esc_html__( 'Previous', 'skillzversity-lms' ) . '</a> ';
		}
		echo '<span class="paging-input">' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'skillzversity-lms' ), $paged, $total_pages ) ) . '</span> ';
		if ( $paged < $total_pages ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( array( 'page' => $page_slug, 'paged' => $paged + 1 ), $extra ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Next', 'skillzversity-lms' ) . ' ›</a>';
		}
		echo '</div></div>';
	}

	public static function fmt_date( $mysql ) {
		if ( ! $mysql || $mysql === '0000-00-00 00:00:00' ) {
			return '—';
		}
		return wp_date( get_option( 'date_format' ), strtotime( $mysql ) );
	}

	public static function fmt_datetime( $mysql ) {
		if ( ! $mysql || $mysql === '0000-00-00 00:00:00' ) {
			return '—';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $mysql ) );
	}
}
