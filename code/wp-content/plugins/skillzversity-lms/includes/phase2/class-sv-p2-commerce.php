<?php
/**
 * Phase 2 (Workstream A) commerce: Categories & Tags admin, course
 * Orders admin, LMS Coupons admin, course Bundles.
 *
 * Loader: require this file, then call SV_P2_Commerce::register().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Commerce {

	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_bundle_cpt' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_menu', array( __CLASS__, 'replace_categories_menu' ), 99 );
		add_action( 'admin_post_sv_p2_term_save', array( __CLASS__, 'term_save' ) );
		add_action( 'admin_post_sv_p2_term_delete', array( __CLASS__, 'term_delete' ) );
		add_action( 'admin_post_sv_p2_coupon_save', array( __CLASS__, 'coupon_save' ) );
		add_action( 'admin_post_sv_p2_coupon_deactivate', array( __CLASS__, 'coupon_deactivate' ) );
		add_action( 'admin_post_sv_p2_bundle_save', array( __CLASS__, 'bundle_save' ) );
		add_action( 'admin_post_sv_p2_bundle_delete', array( __CLASS__, 'bundle_delete' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_paid' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_paid' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_paid' ), 20, 1 );
		add_shortcode( 'sv_bundles', array( __CLASS__, 'shortcode_bundles' ) );
	}

	public static function register_bundle_cpt() {
		register_post_type( 'sv_bundle', array(
			'labels'       => array(
				'name'          => __( 'Course Bundles', 'skillzversity-lms' ),
				'singular_name' => __( 'Course Bundle', 'skillzversity-lms' ),
			),
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title', 'editor', 'thumbnail' ),
		) );
	}

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Categories', 'skillzversity-lms' ), __( 'Categories', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-categories', array( __CLASS__, 'page_categories' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Tags', 'skillzversity-lms' ), __( 'Tags', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-tags', array( __CLASS__, 'page_tags' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Course Orders', 'skillzversity-lms' ), __( 'Orders', 'skillzversity-lms' ), 'manage_options', 'sv-p2-orders', array( __CLASS__, 'page_orders' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Coupons', 'skillzversity-lms' ), __( 'Coupons', 'skillzversity-lms' ), 'manage_options', 'sv-p2-coupons', array( __CLASS__, 'page_coupons' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Bundles', 'skillzversity-lms' ), __( 'Bundles', 'skillzversity-lms' ), 'manage_options', 'sv-p2-bundles', array( __CLASS__, 'page_bundles' ) );
	}

	/** The polished P2 categories screen replaces the stock edit-tags screen in the LMS menu. */
	public static function replace_categories_menu() {
		remove_submenu_page( 'skillzversity-lms', 'edit-tags.php?taxonomy=sv_course_category&post_type=sv_course' );
	}

	private static function guard( $cap ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
	}

	// =====================================================================
	// Categories & Tags
	// =====================================================================

	public static function page_categories() {
		self::terms_page( 'sv_course_category', 'sv-p2-categories', __( 'Course Categories', 'skillzversity-lms' ) );
	}

	public static function page_tags() {
		self::terms_page( SV_P2A_Core::TAG_TAXONOMY, 'sv-p2-tags', __( 'Course Tags', 'skillzversity-lms' ) );
	}

	/** Course counts per term across all non-trash course statuses. @return array<int,int> term_id => count */
	private static function term_course_counts( $taxonomy ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT tt.term_id, COUNT(DISTINCT p.ID) AS cnt FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tt.taxonomy = %s AND p.post_type = 'sv_course' AND p.post_status NOT IN ('trash','auto-draft','inherit') GROUP BY tt.term_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$taxonomy
		) );
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->term_id ] = (int) $row->cnt;
		}
		return $counts;
	}

	private static function terms_page( $taxonomy, $page_slug, $title ) {
		self::guard( 'sv_manage_courses' );
		$tax = get_taxonomy( $taxonomy );
		$edit_id = isset( $_GET['term_id'] ) ? absint( $_GET['term_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_term = $edit_id ? get_term( $edit_id, $taxonomy ) : null;
		if ( $edit_term && is_wp_error( $edit_term ) ) {
			$edit_term = null;
		}
		$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ) );
		$counts = self::term_course_counts( $taxonomy );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $title ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<div style="display:grid;grid-template-columns:minmax(320px,420px) 1fr;gap:24px;align-items:start;">
				<div>
					<h2><?php echo esc_html( $edit_term ? __( 'Edit term', 'skillzversity-lms' ) : __( 'Add new term', 'skillzversity-lms' ) ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'sv_p2_term_save' ); ?>
						<input type="hidden" name="action" value="sv_p2_term_save">
						<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
						<input type="hidden" name="term_id" value="<?php echo esc_attr( $edit_term ? $edit_term->term_id : 0 ); ?>">
						<table class="form-table">
							<tr><th><label for="sv_p2_term_name"><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></label></th>
							<td><input id="sv_p2_term_name" type="text" name="name" class="regular-text" required value="<?php echo esc_attr( $edit_term ? $edit_term->name : '' ); ?>"></td></tr>
							<tr><th><label for="sv_p2_term_slug"><?php esc_html_e( 'Slug', 'skillzversity-lms' ); ?></label></th>
							<td><input id="sv_p2_term_slug" type="text" name="slug" class="regular-text" value="<?php echo esc_attr( $edit_term ? $edit_term->slug : '' ); ?>"><p class="description"><?php esc_html_e( 'Leave empty to generate from the name.', 'skillzversity-lms' ); ?></p></td></tr>
							<?php if ( $tax && $tax->hierarchical ) : ?>
							<tr><th><label for="sv_p2_term_parent"><?php esc_html_e( 'Parent', 'skillzversity-lms' ); ?></label></th>
							<td><select id="sv_p2_term_parent" name="parent">
								<option value="0"><?php esc_html_e( '— None —', 'skillzversity-lms' ); ?></option>
								<?php foreach ( (array) $terms as $t ) : if ( $edit_term && (int) $t->term_id === (int) $edit_term->term_id ) { continue; } ?>
									<option value="<?php echo esc_attr( $t->term_id ); ?>" <?php selected( $edit_term ? (int) $edit_term->parent : 0, (int) $t->term_id ); ?>><?php echo esc_html( $t->name ); ?></option>
								<?php endforeach; ?>
							</select></td></tr>
							<?php endif; ?>
							<tr><th><label for="sv_p2_term_desc"><?php esc_html_e( 'Description', 'skillzversity-lms' ); ?></label></th>
							<td><textarea id="sv_p2_term_desc" name="description" class="large-text" rows="3"><?php echo esc_textarea( $edit_term ? $edit_term->description : '' ); ?></textarea></td></tr>
						</table>
						<p><button type="submit" class="button button-primary"><?php echo esc_html( $edit_term ? __( 'Update term', 'skillzversity-lms' ) : __( 'Add term', 'skillzversity-lms' ) ); ?></button>
						<?php if ( $edit_term ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $page_slug ) ); ?>"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></a><?php endif; ?></p>
					</form>
					<p class="description"><?php esc_html_e( 'Assign categories and tags to courses from the Categories & Tags box on each course edit screen.', 'skillzversity-lms' ); ?></p>
				</div>
				<div>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Slug', 'skillzversity-lms' ); ?></th><?php if ( $tax && $tax->hierarchical ) : ?><th><?php esc_html_e( 'Parent', 'skillzversity-lms' ); ?></th><?php endif; ?><th><?php esc_html_e( 'Courses', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( (array) $terms as $term ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $term->name ); ?></strong><?php if ( $term->description ) : ?><br><span class="description"><?php echo esc_html( wp_trim_words( $term->description, 12 ) ); ?></span><?php endif; ?></td>
								<td><code><?php echo esc_html( $term->slug ); ?></code></td>
								<?php if ( $tax && $tax->hierarchical ) : ?><td><?php $parent = $term->parent ? get_term( $term->parent, $taxonomy ) : null; echo esc_html( $parent && ! is_wp_error( $parent ) ? $parent->name : '—' ); ?></td><?php endif; ?>
								<td><?php echo esc_html( number_format_i18n( $counts[ (int) $term->term_id ] ?? 0 ) ); ?></td>
								<td>
									<a href="<?php echo esc_url( add_query_arg( array( 'page' => $page_slug, 'term_id' => $term->term_id ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Edit', 'skillzversity-lms' ); ?></a> ·
									<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sv_course&' . $taxonomy . '=' . $term->slug ) ); ?>"><?php esc_html_e( 'View courses', 'skillzversity-lms' ); ?></a> ·
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this term? Courses keep their other terms.', 'skillzversity-lms' ) ); ?>');">
										<?php wp_nonce_field( 'sv_p2_term_delete' ); ?>
										<input type="hidden" name="action" value="sv_p2_term_delete">
										<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
										<input type="hidden" name="term_id" value="<?php echo esc_attr( $term->term_id ); ?>">
										<button type="submit" class="button-link" style="color:#b32d2e;"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						<?php if ( empty( $terms ) || is_wp_error( $terms ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No terms yet. Add the first one on the left.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<?php
	}

	private static function term_page_slug( $taxonomy ) {
		return $taxonomy === SV_P2A_Core::TAG_TAXONOMY ? 'sv-p2-tags' : 'sv-p2-categories';
	}

	public static function term_save() {
		self::guard( 'sv_manage_courses' );
		check_admin_referer( 'sv_p2_term_save' );
		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		if ( ! in_array( $taxonomy, array( 'sv_course_category', SV_P2A_Core::TAG_TAXONOMY ), true ) ) {
			wp_die( esc_html__( 'Invalid taxonomy.', 'skillzversity-lms' ) );
		}
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! current_user_can( $tax->cap->manage_terms ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$term_id = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$args = array(
			'slug'        => isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '',
			'description' => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
		);
		if ( $tax->hierarchical ) {
			$args['parent'] = isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0;
		}
		if ( $term_id ) {
			$args['name'] = $name;
			$result = wp_update_term( $term_id, $taxonomy, $args );
			$msg = __( 'Term updated.', 'skillzversity-lms' );
		} else {
			$result = wp_insert_term( $name, $taxonomy, $args );
			$msg = __( 'Term added.', 'skillzversity-lms' );
		}
		if ( is_wp_error( $result ) ) {
			SV_P2A_Core::redirect_with_msg( self::term_page_slug( $taxonomy ), $result->get_error_message(), 'error' );
		}
		SV_P2A_Core::redirect_with_msg( self::term_page_slug( $taxonomy ), $msg );
	}

	public static function term_delete() {
		self::guard( 'sv_manage_courses' );
		check_admin_referer( 'sv_p2_term_delete' );
		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$term_id = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
		if ( ! in_array( $taxonomy, array( 'sv_course_category', SV_P2A_Core::TAG_TAXONOMY ), true ) ) {
			wp_die( esc_html__( 'Invalid taxonomy.', 'skillzversity-lms' ) );
		}
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! current_user_can( $tax->cap->delete_terms ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$result = wp_delete_term( $term_id, $taxonomy );
		if ( is_wp_error( $result ) ) {
			SV_P2A_Core::redirect_with_msg( self::term_page_slug( $taxonomy ), $result->get_error_message(), 'error' );
		}
		SV_P2A_Core::redirect_with_msg( self::term_page_slug( $taxonomy ), __( 'Term deleted.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// Orders
	// =====================================================================

	/** Woo order IDs imported from Tutor history (meta _sv_tutor_order_id). @return int[] */
	public static function legacy_order_ids() {
		global $wpdb;
		$meta_table = $wpdb->prefix . 'wc_orders_meta';
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $meta_table ) );
		if ( $exists ) {
			$ids = $wpdb->get_col( "SELECT order_id FROM {$meta_table} WHERE meta_key = '_sv_tutor_order_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sv_tutor_order_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return array_map( 'intval', (array) $ids );
	}

	/** Order IDs containing at least one LMS product, plus imported Tutor orders. @return int[] */
	public static function lms_order_ids() {
		$product_ids = SV_P2A_Core::lms_product_ids();
		$ids = array();
		if ( ! empty( $product_ids ) ) {
			global $wpdb;
			$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT oi.order_id FROM {$wpdb->prefix}woocommerce_order_items oi INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oim.order_item_id = oi.order_item_id AND oim.meta_key = '_product_id' WHERE oi.order_item_type = 'line_item' AND oim.meta_value IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$product_ids
			) );
		}
		return array_values( array_unique( array_merge( array_map( 'intval', (array) $ids ), self::legacy_order_ids() ) ) );
	}

	public static function page_orders() {
		self::guard( 'manage_options' );
		if ( ! function_exists( 'wc_get_orders' ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Course Orders', 'skillzversity-lms' ) . '</h1><p>' . esc_html__( 'WooCommerce is not active.', 'skillzversity-lms' ) . '</p></div>';
			return;
		}
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 20;

		$order_ids = self::lms_order_ids();
		$total_cached = get_transient( 'sv_p2_course_order_count' );
		if ( false === $total_cached ) {
			set_transient( 'sv_p2_course_order_count', count( $order_ids ), 10 * MINUTE_IN_SECONDS );
		}

		$query = array(
			'include'  => $order_ids ? $order_ids : array( 0 ),
			'paginate' => true,
			'limit'    => $per_page,
			'page'     => $paged,
			'orderby'  => 'date',
			'order'    => 'DESC',
			'status'   => $status !== '' ? array( $status ) : array_keys( wc_get_order_statuses() ),
		);
		if ( $search !== '' ) {
			if ( is_numeric( $search ) ) {
				$query['include'] = array_values( array_intersect( $order_ids, array( (int) $search ) ) ) ?: array( 0 );
			} else {
				$found_user = get_user_by( 'email', $search );
				if ( $found_user ) {
					$query['customer_id'] = (int) $found_user->ID;
				} else {
					$query['include'] = array( 0 );
				}
			}
		}
		$result = wc_get_orders( $query );
		$orders = $result ? $result->orders : array();
		$total = $result ? (int) $result->total : 0;
		$total_pages = $result ? (int) $result->max_num_pages : 1;
		$lms_products = SV_P2A_Core::lms_product_ids();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Course Orders', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<p><?php echo esc_html( sprintf( __( '%s orders contain Skillzversity LMS products (courses, bundles, subscription plans).', 'skillzversity-lms' ), number_format_i18n( $total ) ) ); ?></p>
			<form method="get" style="margin:12px 0;">
				<input type="hidden" name="page" value="sv-p2-orders">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Order # or student email…', 'skillzversity-lms' ); ?>">
				<select name="status">
					<option value=""><?php esc_html_e( 'All statuses', 'skillzversity-lms' ); ?></option>
					<?php foreach ( wc_get_order_statuses() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Order', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course(s) / Item(s)', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Total', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $orders as $order ) : ?>
					<?php
					$items = array();
					$is_legacy = (bool) $order->get_meta( '_sv_tutor_order_id' );
					foreach ( $order->get_items() as $item ) {
						$pid = $item->get_product_id();
						if ( ! in_array( $pid, $lms_products, true ) && ! ( $is_legacy && $item->get_meta( '_sv_tutor_item_id' ) ) ) {
							continue;
						}
						$course_id = $pid ? SV_Enrollment::course_for_product( $pid ) : (int) $item->get_meta( '_sv_course_id' );
						if ( $course_id ) {
							$items[] = get_the_title( $course_id );
						} elseif ( get_post_meta( $pid, '_sv_bundle_id', true ) ) {
							$items[] = sprintf( __( 'Bundle: %s', 'skillzversity-lms' ), get_the_title( (int) get_post_meta( $pid, '_sv_bundle_id', true ) ) );
						} elseif ( get_post_meta( $pid, '_sv_plan_id', true ) ) {
							$items[] = sprintf( __( 'Plan: %s', 'skillzversity-lms' ), get_the_title( (int) get_post_meta( $pid, '_sv_plan_id', true ) ) );
						} else {
							$items[] = $item->get_name();
						}
					}
					$student = $order->get_user();
					$student_label = $student ? $student->display_name . ' (' . $student->user_email . ')' : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() . ' (' . $order->get_billing_email() . ')' );
					?>
					<tr>
						<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></td>
						<td><?php echo esc_html( $student_label ); ?><?php if ( $student ) : ?><br><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-students&user_id=' . (int) $student->ID ) ); ?>"><?php esc_html_e( 'Student record', 'skillzversity-lms' ); ?></a><?php endif; ?></td>
						<td><?php echo esc_html( implode( ', ', $items ) ); ?></td>
						<td><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
						<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
						<td><?php echo esc_html( $order->get_date_created() ? wp_date( get_option( 'date_format' ), $order->get_date_created()->getTimestamp() ) : '—' ); ?></td>
						<td><a class="button button-small" href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><?php esc_html_e( 'View in WooCommerce', 'skillzversity-lms' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $orders ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No course orders found.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
			<?php SV_P2A_Core::pagination( 'sv-p2-orders', $paged, $total_pages, array_filter( array( 'status' => $status, 's' => $search ) ) ); ?>
		</div>
		<?php
	}

	// =====================================================================
	// Coupons
	// =====================================================================

	/** @return WC_Coupon[] coupons scoped to LMS products (ours by meta, or product-restricted to course products). */
	public static function lms_coupons() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return array();
		}
		$posts = get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 200, 'orderby' => 'date', 'order' => 'DESC' ) );
		$course_products = SV_P2A_Core::course_product_ids();
		$coupons = array();
		foreach ( (array) $posts as $post ) {
			$coupon = new WC_Coupon( $post->ID );
			$product_ids = array_map( 'intval', (array) $coupon->get_product_ids() );
			if ( get_post_meta( $post->ID, '_sv_lms_coupon', true ) || array_intersect( $product_ids, $course_products ) ) {
				$coupons[] = $coupon;
			}
		}
		return $coupons;
	}

	public static function page_coupons() {
		self::guard( 'manage_options' );
		if ( ! class_exists( 'WC_Coupon' ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Coupons', 'skillzversity-lms' ) . '</h1><p>' . esc_html__( 'WooCommerce is not active.', 'skillzversity-lms' ) . '</p></div>';
			return;
		}
		$edit_id = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit = $edit_id ? new WC_Coupon( $edit_id ) : null;
		$edit_courses = $edit ? array_map( 'intval', (array) get_post_meta( $edit_id, '_sv_course_ids', true ) ) : array();
		$courses = SV_P2A_Core::all_courses();
		$coupons = self::lms_coupons();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Course Coupons', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<h2><?php echo esc_html( $edit ? __( 'Edit coupon', 'skillzversity-lms' ) : __( 'Create coupon', 'skillzversity-lms' ) ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_coupon_save' ); ?>
				<input type="hidden" name="action" value="sv_p2_coupon_save">
				<input type="hidden" name="coupon_id" value="<?php echo esc_attr( $edit_id ); ?>">
				<table class="form-table">
					<tr><th><label for="sv_p2_coupon_code"><?php esc_html_e( 'Code', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_coupon_code" type="text" name="code" class="regular-text" value="<?php echo esc_attr( $edit ? $edit->get_code() : '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty to auto-generate', 'skillzversity-lms' ); ?>"></td></tr>
					<tr><th><label for="sv_p2_coupon_type"><?php esc_html_e( 'Discount type', 'skillzversity-lms' ); ?></label></th>
					<td><select id="sv_p2_coupon_type" name="discount_type">
						<option value="percent" <?php selected( $edit ? $edit->get_discount_type() : 'percent', 'percent' ); ?>><?php esc_html_e( 'Percentage (%)', 'skillzversity-lms' ); ?></option>
						<option value="fixed_product" <?php selected( $edit ? $edit->get_discount_type() : '', 'fixed_product' ); ?>><?php esc_html_e( 'Fixed amount per course', 'skillzversity-lms' ); ?></option>
					</select></td></tr>
					<tr><th><label for="sv_p2_coupon_amount"><?php esc_html_e( 'Amount', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_coupon_amount" type="number" step="0.01" min="0" name="amount" class="small-text" required value="<?php echo esc_attr( $edit ? $edit->get_amount() : '' ); ?>"></td></tr>
					<tr><th><label for="sv_p2_coupon_expiry"><?php esc_html_e( 'Expiry date', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_coupon_expiry" type="date" name="expiry" value="<?php echo esc_attr( $edit && $edit->get_date_expires() ? wp_date( 'Y-m-d', $edit->get_date_expires()->getTimestamp() ) : '' ); ?>"></td></tr>
					<tr><th><label for="sv_p2_coupon_limit"><?php esc_html_e( 'Usage limit', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_coupon_limit" type="number" min="0" step="1" name="usage_limit" class="small-text" value="<?php echo esc_attr( $edit ? $edit->get_usage_limit() : 0 ); ?>"><p class="description"><?php esc_html_e( '0 = unlimited.', 'skillzversity-lms' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Restrict to courses', 'skillzversity-lms' ); ?></th>
					<td><div style="max-height:200px;overflow:auto;border:1px solid #dcdcde;padding:8px;max-width:560px;">
						<?php foreach ( $courses as $course ) : $pid = SV_Enrollment::product_id( $course->ID ); ?>
							<label style="display:block;"><input type="checkbox" name="course_ids[]" value="<?php echo esc_attr( $course->ID ); ?>" <?php checked( in_array( (int) $course->ID, $edit_courses, true ) ); ?> <?php disabled( ! $pid ); ?>> <?php echo esc_html( $course->post_title ); ?><?php if ( ! $pid ) : ?> <span class="description"><?php esc_html_e( '(free course — no product)', 'skillzversity-lms' ); ?></span><?php endif; ?></label>
						<?php endforeach; ?>
					</div><p class="description"><?php esc_html_e( 'Select none to allow the coupon on all paid courses.', 'skillzversity-lms' ); ?></p></td></tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php echo esc_html( $edit ? __( 'Update coupon', 'skillzversity-lms' ) : __( 'Create coupon', 'skillzversity-lms' ) ); ?></button>
				<?php if ( $edit ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-coupons' ) ); ?>"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></a><?php endif; ?></p>
			</form>

			<h2><?php esc_html_e( 'Existing course coupons', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Code', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Discount', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Courses', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Usage', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Expires', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $coupons as $coupon ) : ?>
					<?php
					$course_ids = array_map( 'intval', (array) get_post_meta( $coupon->get_id(), '_sv_course_ids', true ) );
					$course_names = array();
					foreach ( $course_ids as $cid ) {
						$course_title = get_the_title( $cid );
						if ( $course_title ) {
							$course_names[] = $course_title;
						}
					}
					$amount = (float) $coupon->get_amount();
					if ( $coupon->get_discount_type() === 'percent' ) {
						$amount_str = rtrim( rtrim( sprintf( '%.2F', $amount ), '0' ), '.' );
						$discount_label = sprintf( __( '%s%% off', 'skillzversity-lms' ), $amount_str );
					} else {
						$price_text = function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) : number_format_i18n( $amount, 2 );
						$discount_label = sprintf( __( '%s off', 'skillzversity-lms' ), $price_text );
					}
					$status = get_post_status( $coupon->get_id() );
					$expired = $coupon->get_date_expires() && $coupon->get_date_expires()->getTimestamp() < time();
					?>
					<tr>
						<td><code><?php echo esc_html( $coupon->get_code() ); ?></code></td>
						<td><?php echo esc_html( $discount_label ); ?></td>
						<td><?php echo esc_html( $course_names ? implode( ', ', $course_names ) : __( 'All paid courses', 'skillzversity-lms' ) ); ?></td>
						<td><?php echo esc_html( $coupon->get_usage_count() . ' / ' . ( $coupon->get_usage_limit() ? $coupon->get_usage_limit() : '∞' ) ); ?></td>
						<td><?php echo esc_html( $coupon->get_date_expires() ? wp_date( get_option( 'date_format' ), $coupon->get_date_expires()->getTimestamp() ) : '—' ); ?></td>
						<td><?php echo esc_html( $status !== 'publish' ? __( 'Inactive', 'skillzversity-lms' ) : ( $expired ? __( 'Expired', 'skillzversity-lms' ) : __( 'Active', 'skillzversity-lms' ) ) ); ?></td>
						<td>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'sv-p2-coupons', 'coupon_id' => $coupon->get_id() ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Edit', 'skillzversity-lms' ); ?></a> ·
							<a href="<?php echo esc_url( get_edit_post_link( $coupon->get_id() ) ); ?>"><?php esc_html_e( 'WooCommerce', 'skillzversity-lms' ); ?></a>
							<?php if ( $status === 'publish' ) : ?> ·
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Deactivate this coupon?', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_coupon_deactivate' ); ?>
								<input type="hidden" name="action" value="sv_p2_coupon_deactivate">
								<input type="hidden" name="coupon_id" value="<?php echo esc_attr( $coupon->get_id() ); ?>">
								<button type="submit" class="button-link" style="color:#b32d2e;"><?php esc_html_e( 'Deactivate', 'skillzversity-lms' ); ?></button>
							</form><?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $coupons ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No course coupons yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** Create/update an LMS coupon. Returns WC_Coupon|WP_Error. Shared by the form handler and tests. */
	public static function save_coupon( $data ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error( 'sv_no_woo', __( 'WooCommerce is not active.', 'skillzversity-lms' ) );
		}
		$coupon_id = isset( $data['coupon_id'] ) ? absint( $data['coupon_id'] ) : 0;
		$code = isset( $data['code'] ) ? sanitize_text_field( $data['code'] ) : '';
		if ( $code === '' ) {
			$code = 'SV-' . strtoupper( wp_generate_password( 8, false ) );
		}
		$type = isset( $data['discount_type'] ) && $data['discount_type'] === 'fixed_product' ? 'fixed_product' : 'percent';
		$amount = isset( $data['amount'] ) ? (float) $data['amount'] : 0;
		if ( $amount <= 0 ) {
			return new WP_Error( 'sv_coupon_amount', __( 'Enter a discount amount greater than zero.', 'skillzversity-lms' ) );
		}
		$course_ids = isset( $data['course_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $data['course_ids'] ) ) ) : array();
		$product_ids = array();
		if ( $course_ids ) {
			foreach ( $course_ids as $cid ) {
				$pid = SV_Enrollment::product_id( $cid );
				if ( $pid ) {
					$product_ids[] = $pid;
				}
			}
		} else {
			$product_ids = SV_P2A_Core::course_product_ids();
		}
		$coupon = $coupon_id ? new WC_Coupon( $coupon_id ) : new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->set_product_ids( $product_ids );
		$coupon->set_usage_limit( isset( $data['usage_limit'] ) ? absint( $data['usage_limit'] ) : 0 );
		$expiry = isset( $data['expiry'] ) ? sanitize_text_field( $data['expiry'] ) : '';
		$coupon->set_date_expires( $expiry !== '' ? strtotime( $expiry . ' 23:59:59' ) : null );
		$coupon->set_status( 'publish' );
		$saved_id = $coupon->save();
		if ( ! $saved_id ) {
			return new WP_Error( 'sv_coupon_save', __( 'Coupon could not be saved (the code may already exist).', 'skillzversity-lms' ) );
		}
		update_post_meta( $saved_id, '_sv_lms_coupon', 1 );
		update_post_meta( $saved_id, '_sv_course_ids', $course_ids );
		return $coupon;
	}

	public static function coupon_save() {
		self::guard( 'manage_options' );
		check_admin_referer( 'sv_p2_coupon_save' );
		$result = self::save_coupon( array(
			'coupon_id'     => isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0,
			'code'          => isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '',
			'discount_type' => isset( $_POST['discount_type'] ) ? sanitize_key( wp_unslash( $_POST['discount_type'] ) ) : 'percent',
			'amount'        => isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : 0,
			'expiry'        => isset( $_POST['expiry'] ) ? sanitize_text_field( wp_unslash( $_POST['expiry'] ) ) : '',
			'usage_limit'   => isset( $_POST['usage_limit'] ) ? absint( $_POST['usage_limit'] ) : 0,
			'course_ids'    => isset( $_POST['course_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['course_ids'] ) ) : array(),
		) );
		if ( is_wp_error( $result ) ) {
			SV_P2A_Core::redirect_with_msg( 'sv-p2-coupons', $result->get_error_message(), 'error' );
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-coupons', sprintf( __( 'Coupon %s saved.', 'skillzversity-lms' ), $result->get_code() ) );
	}

	public static function coupon_deactivate() {
		self::guard( 'manage_options' );
		check_admin_referer( 'sv_p2_coupon_deactivate' );
		$coupon_id = isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0;
		if ( $coupon_id && get_post_type( $coupon_id ) === 'shop_coupon' ) {
			wp_update_post( array( 'ID' => $coupon_id, 'post_status' => 'draft' ) );
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-coupons', __( 'Coupon deactivated.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// Bundles
	// =====================================================================

	public static function bundle_courses( $bundle_id ) {
		return array_values( array_filter( array_map( 'absint', (array) get_post_meta( $bundle_id, '_sv_bundle_course_ids', true ) ) ) );
	}

	/** Create/update a bundle + its Woo product. Returns bundle ID|WP_Error. */
	public static function save_bundle( $data ) {
		$bundle_id = isset( $data['bundle_id'] ) ? absint( $data['bundle_id'] ) : 0;
		$name = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';
		if ( $name === '' ) {
			return new WP_Error( 'sv_bundle_name', __( 'Enter a bundle name.', 'skillzversity-lms' ) );
		}
		$course_ids = isset( $data['course_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $data['course_ids'] ) ) ) : array();
		if ( empty( $course_ids ) ) {
			return new WP_Error( 'sv_bundle_courses', __( 'Select at least one course for the bundle.', 'skillzversity-lms' ) );
		}
		$price = isset( $data['price'] ) ? max( 0, (float) $data['price'] ) : 0;
		$post_data = array(
			'post_type'    => 'sv_bundle',
			'post_status'  => 'publish',
			'post_title'   => $name,
			'post_content' => isset( $data['description'] ) ? sanitize_textarea_field( $data['description'] ) : '',
		);
		if ( $bundle_id ) {
			$post_data['ID'] = $bundle_id;
			$saved = wp_update_post( $post_data, true );
		} else {
			$saved = wp_insert_post( $post_data, true );
		}
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$bundle_id = (int) $saved;
		update_post_meta( $bundle_id, '_sv_bundle_course_ids', $course_ids );
		update_post_meta( $bundle_id, '_sv_bundle_price', $price );

		$product_id = isset( $data['product_id'] ) ? absint( $data['product_id'] ) : (int) get_post_meta( $bundle_id, '_sv_bundle_product_id', true );
		$product_id = SV_P2A_Core::sync_product( $product_id, $name, $price, '_sv_bundle_id', $bundle_id );
		if ( $product_id ) {
			update_post_meta( $bundle_id, '_sv_bundle_product_id', $product_id );
		}
		return $bundle_id;
	}

	public static function page_bundles() {
		self::guard( 'manage_options' );
		$edit_id = isset( $_GET['bundle_id'] ) ? absint( $_GET['bundle_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit = $edit_id ? get_post( $edit_id ) : null;
		if ( $edit && $edit->post_type !== 'sv_bundle' ) {
			$edit = null;
		}
		$bundles = get_posts( array( 'post_type' => 'sv_bundle', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		$courses = SV_P2A_Core::all_courses();
		$edit_courses = $edit ? self::bundle_courses( $edit->ID ) : array();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Course Bundles', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<h2><?php echo esc_html( $edit ? __( 'Edit bundle', 'skillzversity-lms' ) : __( 'Create bundle', 'skillzversity-lms' ) ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_bundle_save' ); ?>
				<input type="hidden" name="action" value="sv_p2_bundle_save">
				<input type="hidden" name="bundle_id" value="<?php echo esc_attr( $edit ? $edit->ID : 0 ); ?>">
				<table class="form-table">
					<tr><th><label for="sv_p2_bundle_name"><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_bundle_name" type="text" name="name" class="regular-text" required value="<?php echo esc_attr( $edit ? $edit->post_title : '' ); ?>"></td></tr>
					<tr><th><label for="sv_p2_bundle_price"><?php esc_html_e( 'Price', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_bundle_price" type="number" step="0.01" min="0" name="price" class="small-text" value="<?php echo esc_attr( $edit ? get_post_meta( $edit->ID, '_sv_bundle_price', true ) : '' ); ?>"> <?php echo esc_html( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ); ?></td></tr>
					<tr><th><label for="sv_p2_bundle_desc"><?php esc_html_e( 'Description', 'skillzversity-lms' ); ?></label></th>
					<td><textarea id="sv_p2_bundle_desc" name="description" class="large-text" rows="3"><?php echo esc_textarea( $edit ? $edit->post_content : '' ); ?></textarea></td></tr>
					<tr><th><?php esc_html_e( 'Courses in bundle', 'skillzversity-lms' ); ?></th>
					<td><div style="max-height:240px;overflow:auto;border:1px solid #dcdcde;padding:8px;max-width:560px;">
						<?php foreach ( $courses as $course ) : ?>
							<label style="display:block;"><input type="checkbox" name="course_ids[]" value="<?php echo esc_attr( $course->ID ); ?>" <?php checked( in_array( (int) $course->ID, $edit_courses, true ) ); ?>> <?php echo esc_html( $course->post_title ); ?></label>
						<?php endforeach; ?>
					</div></td></tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php echo esc_html( $edit ? __( 'Update bundle', 'skillzversity-lms' ) : __( 'Create bundle', 'skillzversity-lms' ) ); ?></button>
				<?php if ( $edit ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-bundles' ) ); ?>"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></a><?php endif; ?></p>
				<p class="description"><?php esc_html_e( 'A WooCommerce product is created/updated automatically and kept in sync with the bundle name and price. Buying it enrolls the student in every course above. Show bundles on the site with the [sv_bundles] shortcode.', 'skillzversity-lms' ); ?></p>
			</form>

			<h2><?php esc_html_e( 'Existing bundles', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Bundle', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Courses', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Price', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Product', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $bundles as $bundle ) : $pid = (int) get_post_meta( $bundle->ID, '_sv_bundle_product_id', true ); ?>
					<tr>
						<td><strong><?php echo esc_html( $bundle->post_title ); ?></strong></td>
						<td><?php echo esc_html( number_format_i18n( count( self::bundle_courses( $bundle->ID ) ) ) ); ?></td>
						<td><?php echo wp_kses_post( function_exists( 'wc_price' ) ? wc_price( function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( (float) get_post_meta( $bundle->ID, '_sv_bundle_price', true ) ) : (float) get_post_meta( $bundle->ID, '_sv_bundle_price', true ) ) : esc_html( get_post_meta( $bundle->ID, '_sv_bundle_price', true ) ) ); ?></td>
						<td><?php if ( $pid ) : ?><a href="<?php echo esc_url( get_edit_post_link( $pid ) ); ?>">#<?php echo esc_html( $pid ); ?></a><?php else : ?>—<?php endif; ?></td>
						<td>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'sv-p2-bundles', 'bundle_id' => $bundle->ID ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Edit', 'skillzversity-lms' ); ?></a> ·
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this bundle? Existing enrollments are kept.', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_bundle_delete' ); ?>
								<input type="hidden" name="action" value="sv_p2_bundle_delete">
								<input type="hidden" name="bundle_id" value="<?php echo esc_attr( $bundle->ID ); ?>">
								<button type="submit" class="button-link" style="color:#b32d2e;"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $bundles ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No bundles yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function bundle_save() {
		self::guard( 'manage_options' );
		check_admin_referer( 'sv_p2_bundle_save' );
		$result = self::save_bundle( array(
			'bundle_id'   => isset( $_POST['bundle_id'] ) ? absint( $_POST['bundle_id'] ) : 0,
			'name'        => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'price'       => isset( $_POST['price'] ) ? (float) wp_unslash( $_POST['price'] ) : 0,
			'description' => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
			'course_ids'  => isset( $_POST['course_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['course_ids'] ) ) : array(),
		) );
		if ( is_wp_error( $result ) ) {
			SV_P2A_Core::redirect_with_msg( 'sv-p2-bundles', $result->get_error_message(), 'error' );
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-bundles', __( 'Bundle saved.', 'skillzversity-lms' ) );
	}

	public static function bundle_delete() {
		self::guard( 'manage_options' );
		check_admin_referer( 'sv_p2_bundle_delete' );
		$bundle_id = isset( $_POST['bundle_id'] ) ? absint( $_POST['bundle_id'] ) : 0;
		if ( $bundle_id && get_post_type( $bundle_id ) === 'sv_bundle' ) {
			$pid = (int) get_post_meta( $bundle_id, '_sv_bundle_product_id', true );
			wp_delete_post( $bundle_id, true );
			if ( $pid ) {
				wp_update_post( array( 'ID' => $pid, 'post_status' => 'draft' ) );
			}
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-bundles', __( 'Bundle deleted. Its product was set to draft; existing enrollments were kept.', 'skillzversity-lms' ) );
	}

	/** Enroll bundle buyers into every member course. Runs alongside SV_WooCommerce::on_order_completed. */
	public static function on_order_paid( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_user_id() ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			$bundle_id = (int) get_post_meta( $item->get_product_id(), '_sv_bundle_id', true );
			if ( ! $bundle_id ) {
				continue;
			}
			if ( $order->get_meta( '_sv_p2_bundle_done_' . $bundle_id ) ) {
				continue;
			}
			foreach ( self::bundle_courses( $bundle_id ) as $course_id ) {
				SV_Enrollment::enroll( (int) $order->get_user_id(), $course_id, 'bundle' );
			}
			$order->update_meta_data( '_sv_p2_bundle_done_' . $bundle_id, 1 );
		}
		$order->save();
	}

	/** [sv_bundles] — bundle cards with buy buttons. No assets enqueued; uses LMS card classes when present. */
	public static function shortcode_bundles() {
		$bundles = get_posts( array( 'post_type' => 'sv_bundle', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		if ( empty( $bundles ) ) {
			return '<p>' . esc_html__( 'No bundles available right now.', 'skillzversity-lms' ) . '</p>';
		}
		ob_start();
		echo '<div class="sv-bundles" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;">';
		foreach ( $bundles as $bundle ) {
			$pid = (int) get_post_meta( $bundle->ID, '_sv_bundle_product_id', true );
			echo '<div class="sv-bundle-card" style="border:1px solid #e2e2e2;border-radius:10px;padding:18px;">';
			echo '<h3>' . esc_html( $bundle->post_title ) . '</h3>';
			if ( $bundle->post_content ) {
				echo '<p>' . esc_html( wp_trim_words( $bundle->post_content, 30 ) ) . '</p>';
			}
			echo '<ul>';
			foreach ( self::bundle_courses( $bundle->ID ) as $cid ) {
				echo '<li>' . esc_html( get_the_title( $cid ) ) . '</li>';
			}
			echo '</ul>';
			echo '<p><strong>' . wp_kses_post( function_exists( 'wc_price' ) ? wc_price( function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( (float) get_post_meta( $bundle->ID, '_sv_bundle_price', true ) ) : (float) get_post_meta( $bundle->ID, '_sv_bundle_price', true ) ) : '' ) . '</strong></p>';
			$url = SV_P2A_Core::buy_url( $pid );
			if ( $url ) {
				echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Buy bundle', 'skillzversity-lms' ) . '</a></p>';
			}
			echo '</div>';
		}
		echo '</div>';
		return ob_get_clean();
	}
}
