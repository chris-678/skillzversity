<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: Categories & Tags (segments 2–3).
 *
 * Keeps the native WP taxonomy screens (edit-tags.php) restyled to the
 * replica design via the commerce CSS bundle, and adds:
 *  - category thumbnail (term meta _sv_thumbnail_id) on add/edit forms,
 *    an Image column, and a media-picker (commerce JS),
 *  - a Count column linking to the replica Courses list filtered by the
 *    term (admin.php?page=sv-courses&category=ID / &tag=ID),
 *  - AJAX term creation for the course builder (svr_category_create,
 *    svr_tag_create).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Taxonomy {

	const CATEGORY = 'sv_course_category';
	const TAG      = 'sv_course_tag';
	const THUMB    = '_sv_thumbnail_id';

	/** @var array<int,int>|null per-request course counts (term_id => count) */
	private static $counts_cache = array();

	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_media' ) );

		// Category thumbnail fields (add + edit).
		add_action( self::CATEGORY . '_add_form_fields', array( __CLASS__, 'add_thumbnail_field' ) );
		add_action( self::CATEGORY . '_edit_form_fields', array( __CLASS__, 'edit_thumbnail_field' ) );
		add_action( 'created_' . self::CATEGORY, array( __CLASS__, 'save_thumbnail' ) );
		add_action( 'edited_' . self::CATEGORY, array( __CLASS__, 'save_thumbnail' ) );

		// Columns: Image (categories) + Count link override (both taxonomies).
		add_filter( 'manage_edit-' . self::CATEGORY . '_columns', array( __CLASS__, 'category_columns' ) );
		add_filter( 'manage_edit-' . self::TAG . '_columns', array( __CLASS__, 'tag_columns' ) );
		add_filter( 'manage_' . self::CATEGORY . '_custom_column', array( __CLASS__, 'custom_column' ), 10, 3 );
		add_filter( 'manage_' . self::TAG . '_custom_column', array( __CLASS__, 'custom_column' ), 10, 3 );
		add_filter( 'manage_edit-' . self::CATEGORY . '_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_filter( 'manage_edit-' . self::TAG . '_sortable_columns', array( __CLASS__, 'sortable_columns' ) );

		// Builder "Add new" term creation.
		add_action( 'wp_ajax_svr_category_create', array( __CLASS__, 'ajax_category_create' ) );
		add_action( 'wp_ajax_svr_tag_create', array( __CLASS__, 'ajax_tag_create' ) );
	}

	// ---------------------------------------------------------------------
	// Term meta
	// ---------------------------------------------------------------------

	public static function register_meta() {
		register_term_meta( self::CATEGORY, self::THUMB, array(
			'type'              => 'integer',
			'single'            => true,
			'default'           => 0,
			'sanitize_callback' => 'absint',
			'show_in_rest'      => false,
			'auth_callback'     => static function () {
				return current_user_can( 'sv_manage_courses' );
			},
		) );
	}

	public static function thumbnail_id( $term_id ) {
		return (int) get_term_meta( (int) $term_id, self::THUMB, true );
	}

	// ---------------------------------------------------------------------
	// Media picker assets (core already enqueues the commerce bundle here)
	// ---------------------------------------------------------------------

	public static function enqueue_media( $hook ) {
		global $pagenow;
		if ( ! in_array( $pagenow, array( 'edit-tags.php', 'term.php' ), true ) ) {
			return;
		}
		$taxonomy = isset( $_REQUEST['taxonomy'] ) ? sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $taxonomy === self::CATEGORY ) {
			wp_enqueue_media();
		}
	}

	// ---------------------------------------------------------------------
	// Thumbnail form fields
	// ---------------------------------------------------------------------

	private static function thumbnail_control( $attachment_id ) {
		$thumb = $attachment_id ? wp_get_attachment_image( $attachment_id, 'thumbnail', false, array( 'class' => 'svr-term-thumb-img' ) ) : '';
		ob_start();
		?>
		<div class="svr-term-thumb" data-svr-term-thumb>
			<div class="svr-term-thumb-preview" data-svr-thumb-preview><?php echo $thumb; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image escapes. ?></div>
			<input type="hidden" name="sv_thumbnail_id" value="<?php echo esc_attr( $attachment_id ); ?>" data-svr-thumb-input>
			<button type="button" class="button" data-svr-thumb-pick><?php esc_html_e( 'Upload Thumbnail', 'skillzversity-lms' ); ?></button>
			<button type="button" class="button" data-svr-thumb-remove<?php echo $attachment_id ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'skillzversity-lms' ); ?></button>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function add_thumbnail_field() {
		wp_nonce_field( 'sv_replica_term_thumbnail', 'sv_term_thumbnail_nonce' );
		?>
		<div class="form-field term-sv-thumbnail-wrap">
			<label for="sv-thumbnail-id"><?php esc_html_e( 'Thumbnail', 'skillzversity-lms' ); ?></label>
			<?php echo self::thumbnail_control( 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<p><?php esc_html_e( 'Shown next to the category in course listings.', 'skillzversity-lms' ); ?></p>
		</div>
		<?php
	}

	public static function edit_thumbnail_field( $term ) {
		wp_nonce_field( 'sv_replica_term_thumbnail', 'sv_term_thumbnail_nonce' );
		?>
		<tr class="form-field term-sv-thumbnail-wrap">
			<th scope="row"><label for="sv-thumbnail-id"><?php esc_html_e( 'Thumbnail', 'skillzversity-lms' ); ?></label></th>
			<td>
				<?php echo self::thumbnail_control( self::thumbnail_id( $term->term_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<p class="description"><?php esc_html_e( 'Shown next to the category in course listings.', 'skillzversity-lms' ); ?></p>
			</td>
		</tr>
		<?php
	}

	public static function save_thumbnail( $term_id ) {
		if ( ! isset( $_POST['sv_term_thumbnail_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_term_thumbnail_nonce'] ) ), 'sv_replica_term_thumbnail' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return;
		}
		$tax = get_taxonomy( self::CATEGORY );
		if ( ! $tax || ! current_user_can( $tax->cap->manage_terms ) ) {
			return;
		}
		$attachment_id = isset( $_POST['sv_thumbnail_id'] ) ? absint( $_POST['sv_thumbnail_id'] ) : 0;
		if ( $attachment_id && get_post_type( $attachment_id ) !== 'attachment' ) {
			$attachment_id = 0;
		}
		if ( $attachment_id ) {
			update_term_meta( (int) $term_id, self::THUMB, $attachment_id );
		} else {
			delete_term_meta( (int) $term_id, self::THUMB );
		}
	}

	// ---------------------------------------------------------------------
	// List columns
	// ---------------------------------------------------------------------

	/** Replace the native "posts" (Count) column with our linked count; add Image for categories. */
	public static function category_columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( $key === 'cb' ) {
				$out['cb'] = $label;
				$out['sv_thumbnail'] = __( 'Image', 'skillzversity-lms' );
				continue;
			}
			if ( $key === 'posts' ) {
				$out['sv_count'] = __( 'Count', 'skillzversity-lms' );
				continue;
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['sv_thumbnail'] ) ) {
			$out = array_merge( array( 'sv_thumbnail' => __( 'Image', 'skillzversity-lms' ) ), $out );
		}
		if ( ! isset( $out['sv_count'] ) ) {
			$out['sv_count'] = __( 'Count', 'skillzversity-lms' );
		}
		return $out;
	}

	public static function tag_columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( $key === 'posts' ) {
				$out['sv_count'] = __( 'Count', 'skillzversity-lms' );
				continue;
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['sv_count'] ) ) {
			$out['sv_count'] = __( 'Count', 'skillzversity-lms' );
		}
		return $out;
	}

	public static function sortable_columns( $columns ) {
		$columns['sv_count'] = 'count';
		return $columns;
	}

	/** Course counts per term across all non-trash course statuses. @return array<int,int> */
	public static function course_counts( $taxonomy ) {
		if ( isset( self::$counts_cache[ $taxonomy ] ) ) {
			return self::$counts_cache[ $taxonomy ];
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT tt.term_id, COUNT(DISTINCT p.ID) AS cnt FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_type = 'sv_course' AND p.post_status NOT IN ('trash','auto-draft','inherit') GROUP BY tt.term_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$taxonomy
		) );
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->term_id ] = (int) $row->cnt;
		}
		self::$counts_cache[ $taxonomy ] = $counts;
		return $counts;
	}

	public static function custom_column( $out, $column, $term_id ) {
		$term = get_term( (int) $term_id );
		if ( ! $term || is_wp_error( $term ) ) {
			return $out;
		}
		if ( $column === 'sv_thumbnail' ) {
			$attachment_id = self::thumbnail_id( $term_id );
			if ( $attachment_id ) {
				$img = wp_get_attachment_image( $attachment_id, array( 48, 48 ), false, array( 'class' => 'svr-term-thumb-col' ) );
				return $img ? $img : '<span class="svr-term-thumb-empty">—</span>';
			}
			return '<span class="svr-term-thumb-empty" aria-hidden="true"></span>';
		}
		if ( $column === 'sv_count' ) {
			$counts = self::course_counts( $term->taxonomy );
			$count  = $counts[ (int) $term_id ] ?? 0;
			$param  = $term->taxonomy === self::TAG ? 'tag' : 'category';
			$url    = add_query_arg( array( 'page' => 'sv-courses', $param => (int) $term_id ), admin_url( 'admin.php' ) );
			return '<a href="' . esc_url( $url ) . '">' . esc_html( number_format_i18n( $count ) ) . '</a>';
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Builder AJAX
	// ---------------------------------------------------------------------

	private static function create_term( $taxonomy ) {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! current_user_can( $tax->cap->manage_terms ) ) {
			SV_Replica_Core::json_err( __( 'You do not have permission to do that.', 'skillzversity-lms' ), 403 );
		}
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( $name === '' ) {
			SV_Replica_Core::json_err( __( 'Enter a name.', 'skillzversity-lms' ) );
		}
		$args = array();
		if ( $tax->hierarchical && isset( $_POST['parent'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$args['parent'] = absint( $_POST['parent'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$result = wp_insert_term( $name, $taxonomy, $args );
		if ( is_wp_error( $result ) ) {
			if ( $result->get_error_code() === 'term_exists' ) {
				$existing_id = (int) $result->get_error_data();
				$existing    = get_term( $existing_id, $taxonomy );
				if ( $existing && ! is_wp_error( $existing ) ) {
					SV_Replica_Core::json_ok( array(
						'id'     => (int) $existing->term_id,
						'name'   => $existing->name,
						'slug'   => $existing->slug,
						'parent' => (int) $existing->parent,
						'exists' => true,
					) );
				}
			}
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		$term = get_term( (int) $result['term_id'], $taxonomy );
		SV_Replica_Core::json_ok( array(
			'id'     => (int) $term->term_id,
			'name'   => $term->name,
			'slug'   => $term->slug,
			'parent' => (int) $term->parent,
			'exists' => false,
		), __( 'Added.', 'skillzversity-lms' ) );
	}

	public static function ajax_category_create() {
		self::create_term( self::CATEGORY );
	}

	public static function ajax_tag_create() {
		self::create_term( self::TAG );
	}
}
