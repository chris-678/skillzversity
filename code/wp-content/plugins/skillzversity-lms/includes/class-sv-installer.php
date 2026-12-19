<?php
/**
 * Clean-install completion: schema, required pages, front-page wiring
 * and the registration default.
 *
 * Runs on plugin activation and from the versioned upgrade routine
 * (SV_LMS::maybe_upgrade, hooked on init + admin_init). Every step is
 * idempotent and matched by slug / current option value, so on a site
 * that already has its pages and settings (production) the whole
 * routine is a no-op: existing pages are never edited, options that
 * already hold a value are never overwritten, and rewrite rules are
 * flushed only when a page was actually created.
 *
 * Page set (derived from production's actual pages + theme templates):
 *   home      Home                 (front page; theme front-page.php)
 *   login     Login                page-templates/template-auth.php
 *   register  Create Account       page-templates/template-register.php
 *   dashboard Dashboard            page-templates/template-dashboard.php
 *             ("My learning" — the student landing after login)
 *   settings  Settings             [sv_profile_edit] [sv_social_accounts]
 *   teach     Teach on Skillzversity  page-templates/template-instructor.php
 *   learn     Learn                page-templates/template-learn.php
 *   articles  Articles             posts page (created only when unset)
 * The course catalogue needs no page: the sv_course post type archive
 * serves /courses/ (has_archive + rewrite slug from course_base).
 *
 * Registration default (IU-4): a fresh install opens student
 * registration (users_can_register=1) exactly once. The option
 * `sv_lms_registration_default_applied` records that the LMS made
 * that call; saving LMS settings also sets it (see
 * SV_Settings::sync_legacy). Sites whose sv_lms_settings already
 * exist are treated as admin-decided and are never overridden.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Installer {

	const REG_FLAG = 'sv_lms_registration_default_applied';

	/**
	 * Full install/upgrade pass. Safe to call repeatedly.
	 *
	 * @return array{pages_created:string[],front_page_set:bool,posts_page_set:bool,registration_opened:bool}
	 */
	public static function run() {
		self::install_schema();
		SV_DB::add_roles_and_caps();

		$pages = self::ensure_pages();

		$front_set = false;
		if ( ! empty( $pages['home'] ) ) {
			$current_front = (int) get_option( 'page_on_front', 0 );
			$front_ok      = 'page' === get_option( 'show_on_front' ) && $current_front > 0 && get_post( $current_front );
			if ( ! $front_ok ) {
				update_option( 'show_on_front', 'page' );
				update_option( 'page_on_front', (int) $pages['home'] );
				$front_set = true;
			}
		}

		$posts_set = false;
		$current_posts = (int) get_option( 'page_for_posts', 0 );
		if ( ! $current_posts || ! get_post( $current_posts ) ) {
			$articles = self::ensure_page( 'articles', __( 'Articles', 'skillzversity-lms' ), '', '' );
			if ( $articles['id'] ) {
				update_option( 'page_for_posts', (int) $articles['id'] );
				$posts_set = true;
				if ( $articles['created'] ) {
					$pages['created'][] = 'articles';
				}
			}
		}

		$registration_opened = self::ensure_registration_default();

		// First-run settings: only when the settings option has never
		// been created. maybe_migrate() now resolves the register /
		// dashboard / login slugs against the pages created above and
		// keeps student registration open on a fresh install.
		if ( null === get_option( 'sv_lms_settings', null ) && class_exists( 'SV_Settings' ) ) {
			SV_Settings::maybe_migrate();
		}

		if ( ! empty( $pages['created'] ) ) {
			SV_LMS::add_rewrite_rules();
			flush_rewrite_rules();
		}

		return array(
			'pages_created'       => $pages['created'],
			'front_page_set'      => $front_set,
			'posts_page_set'      => $posts_set,
			'registration_opened' => $registration_opened,
		);
	}

	/**
	 * Create/upgrade every LMS table and column. Each module installer
	 * is version-checked internally, so repeat calls are cheap no-ops.
	 * This is what makes the schema complete at activation instead of
	 * waiting for the first wp-admin visit (IU-5); the admin_init
	 * hooks remain as a safety net.
	 */
	public static function install_schema() {
		SV_DB::create_tables();
		if ( class_exists( 'SV_P2A_Core' ) ) {
			SV_P2A_Core::maybe_install();
		}
		if ( class_exists( 'SV_P2_DB' ) ) {
			SV_P2_DB::maybe_install();
		}
		if ( class_exists( 'SV_P2_Instructors' ) ) {
			SV_P2_Instructors::maybe_create_tables();
		}
		if ( class_exists( 'SV_Notifications_Center' ) ) {
			SV_Notifications_Center::maybe_install();
		}
		if ( class_exists( 'SV_Replica_Core' ) ) {
			SV_Replica_Core::maybe_install();
		}
	}

	/**
	 * Required front-end pages, matched by slug. Existing pages are
	 * returned untouched (never edited, never duplicated).
	 *
	 * @return array{created:string[]} plus slug => page ID entries.
	 */
	public static function ensure_pages() {
		$defs = array(
			'home'      => array( __( 'Home', 'skillzversity-lms' ), '', '' ),
			'login'     => array( __( 'Login', 'skillzversity-lms' ), 'page-templates/template-auth.php', '<p><a href="' . esc_url( wp_login_url( home_url( '/dashboard/' ) ) ) . '">' . esc_html__( 'Log in to continue to your dashboard', 'skillzversity-lms' ) . '</a></p>' ),
			'register'  => array( __( 'Create Account', 'skillzversity-lms' ), 'page-templates/template-register.php', '[sv_register_form]' ),
			'dashboard' => array( __( 'Dashboard', 'skillzversity-lms' ), 'page-templates/template-dashboard.php', '[sv_dashboard]' ),
			'settings'  => array( __( 'Settings', 'skillzversity-lms' ), '', "[sv_profile_edit]\n\n[sv_social_accounts]" ),
			'teach'     => array( __( 'Teach on Skillzversity', 'skillzversity-lms' ), 'page-templates/template-instructor.php', '[sv_instructor]' ),
			'learn'     => array( __( 'Learn', 'skillzversity-lms' ), 'page-templates/template-learn.php', '[sv_learn]' ),
		);

		$out = array( 'created' => array() );
		foreach ( $defs as $slug => $def ) {
			$result = self::ensure_page( $slug, $def[0], $def[1], $def[2] );
			$out[ $slug ] = $result['id'];
			if ( $result['created'] ) {
				$out['created'][] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Create one page by slug if (and only if) no page with that slug
	 * exists in any status. The theme template is assigned when the
	 * active theme ships it; otherwise the shortcode fallback content
	 * is used so the page still works under another theme. When the
	 * template exists, content stays empty because the templates
	 * render the shortcodes themselves (matching production).
	 *
	 * @return array{id:int,created:bool}
	 */
	public static function ensure_page( $slug, $title, $template, $fallback_content ) {
		$existing = get_page_by_path( $slug, OBJECT, 'page' );
		if ( $existing ) {
			self::maybe_assign_template( $existing, $template, $fallback_content );
			return array( 'id' => (int) $existing->ID, 'created' => false );
		}
		if ( ! $existing ) {
			// get_page_by_path only matches published pages by default
			// path lookup; also check drafts/trash so we never create
			// a duplicate slug next to an unpublished page.
			$found = get_posts(
				array(
					'post_type'      => 'page',
					'name'           => $slug,
					'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);
			if ( $found ) {
				return array( 'id' => (int) $found[0], 'created' => false );
			}
		}

		$use_template = '' !== $template && locate_template( $template );
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_content' => $use_template ? '' : $fallback_content,
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return array( 'id' => 0, 'created' => false );
		}
		if ( $use_template ) {
			update_post_meta( (int) $id, '_wp_page_template', $template );
		}
		// Mark installer-created pages so a later theme activation can
		// swap fallback shortcode content for the real template.
		// Pages the installer did not create are never touched.
		update_post_meta( (int) $id, '_sv_installer_page', 1 );
		update_post_meta( (int) $id, '_sv_installer_fallback', $fallback_content );
		return array( 'id' => (int) $id, 'created' => true );
	}

	/**
	 * If the installer created this page with shortcode fallback
	 * content (theme not yet active at activation time) and the
	 * active theme now ships the page template, assign the template
	 * and clear the fallback content the template would duplicate.
	 * Only installer-created pages whose content is still exactly
	 * the fallback are touched — admin edits always win.
	 */
	private static function maybe_assign_template( $page, $template, $fallback_content ) {
		if ( '' === $template || ! locate_template( $template ) ) {
			return;
		}
		if ( ! get_post_meta( $page->ID, '_sv_installer_page', true ) ) {
			return;
		}
		if ( get_post_meta( $page->ID, '_wp_page_template', true ) === $template ) {
			return;
		}
		$stored_fallback = (string) get_post_meta( $page->ID, '_sv_installer_fallback', true );
		if ( '' === $stored_fallback || (string) $page->post_content !== $stored_fallback ) {
			return;
		}
		update_post_meta( $page->ID, '_wp_page_template', $template );
		wp_update_post(
			array(
				'ID'           => $page->ID,
				'post_content' => '',
			)
		);
	}

	/**
	 * Open student registration on a fresh install, once (IU-4).
	 *
	 * Never overrides a decision that already exists: if the flag is
	 * set, or LMS settings have ever been saved, the current
	 * users_can_register value stands. Returns true when this call
	 * opened registration.
	 */
	public static function ensure_registration_default() {
		if ( get_option( self::REG_FLAG ) ) {
			return false;
		}
		if ( null !== get_option( 'sv_lms_settings', null ) ) {
			// Settings exist: this site's registration state was
			// already decided (by an admin save or an earlier
			// migration). Respect it; do not write anything.
			return false;
		}
		update_option( 'users_can_register', 1 );
		update_option( self::REG_FLAG, 1, false );
		return true;
	}

	/**
	 * IU-9: WP-CLI installs on Apache get DB rewrite rules but no
	 * .htaccess, so pretty URLs 404 until permalinks are saved once.
	 * Surface that as an admin notice instead of a silent trap.
	 */
	public static function maybe_htaccess_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $is_apache;
		if ( empty( $is_apache ) || ! get_option( 'permalink_structure' ) ) {
			return;
		}
		$htaccess = ABSPATH . '.htaccess';
		if ( file_exists( $htaccess ) && false !== strpos( (string) file_get_contents( $htaccess ), 'RewriteEngine' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Skillzversity LMS: pretty URLs are enabled but no Apache .htaccess rewrite block was found. Visit Settings → Permalinks and save once so WordPress writes it (WP-CLI activation cannot).', 'skillzversity-lms' ) . '</p></div>';
	}
}
