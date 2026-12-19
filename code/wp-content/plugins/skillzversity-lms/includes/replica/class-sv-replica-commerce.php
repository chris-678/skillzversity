<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: Orders, Subscriptions,
 * Coupons (segments 4–6).
 *
 * Orders: HPOS-optimized list over Woo orders containing LMS products
 * (course/bundle/plan products + imported Tutor orders), Tutor-style
 * detail with cancel/refund/notes/activities, printable invoice.
 * Subscriptions: replica list over Phase 2 subscription passes
 * (SV_P2_Subscriptions storage) with status transitions, manual grants,
 * and expiry enforcement via the Phase 2 access filter.
 * Coupons: Woo shop_coupon storage with LMS scope meta, Tutor-style
 * editor with live preview, code + automatic coupon engine.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Commerce {

	const PER_PAGE = 20;

	/** Coupon scopes: key => label. */
	public static function coupon_scopes() {
		return array(
			'all_courses_bundles' => __( 'All courses and bundles', 'skillzversity-lms' ),
			'all_courses'         => __( 'All courses', 'skillzversity-lms' ),
			'all_bundles'         => __( 'All bundles', 'skillzversity-lms' ),
			'specific'            => __( 'Specific courses/bundles/category', 'skillzversity-lms' ),
			'all_plans'           => __( 'All Membership Plans', 'skillzversity-lms' ),
			'specific_plans'      => __( 'Specific Membership Plans', 'skillzversity-lms' ),
		);
	}

	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'handle_bulk' ) );

		// Orders AJAX.
		add_action( 'wp_ajax_svr_order_cancel', array( __CLASS__, 'ajax_order_cancel' ) );
		add_action( 'wp_ajax_svr_order_refund', array( __CLASS__, 'ajax_order_refund' ) );
		add_action( 'wp_ajax_svr_order_note', array( __CLASS__, 'ajax_order_note' ) );

		// Subscriptions AJAX.
		add_action( 'wp_ajax_svr_sub_status', array( __CLASS__, 'ajax_sub_status' ) );
		add_action( 'wp_ajax_svr_sub_extend', array( __CLASS__, 'ajax_sub_extend' ) );
		add_action( 'wp_ajax_svr_sub_create', array( __CLASS__, 'ajax_sub_create' ) );
		add_action( 'wp_ajax_svr_student_search', array( __CLASS__, 'ajax_student_search' ) );

		// Coupons AJAX.
		add_action( 'wp_ajax_svr_coupon_save', array( __CLASS__, 'ajax_coupon_save' ) );
		add_action( 'wp_ajax_svr_coupon_items_search', array( __CLASS__, 'ajax_coupon_items_search' ) );

		// Coupon validity (start date + minimum quantity) + automatic engine.
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'coupon_is_valid' ), 10, 2 );
		add_filter( 'woocommerce_coupon_error', array( __CLASS__, 'coupon_error_message' ), 10, 3 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_automatic_coupons' ), 20 );

		// Order count cache invalidation.
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'bust_order_counts' ) );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'bust_order_counts' ) );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'bust_order_counts' ) );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'bust_order_counts' ) );
		add_action( 'woocommerce_untrash_order', array( __CLASS__, 'bust_order_counts' ) );
	}

	// =====================================================================
	// Shared helpers
	// =====================================================================

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
	}

	private static function woo_missing( $title ) {
		SV_Replica_Core::page_open( $title );
		SV_Replica_Core::empty_state( __( 'WooCommerce is not active.', 'skillzversity-lms' ) );
		SV_Replica_Core::page_close();
	}

	private static function notice() {
		if ( isset( $_GET['svr_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type = isset( $_GET['svr_msg_type'] ) && sanitize_key( wp_unslash( $_GET['svr_msg_type'] ) ) === 'error' ? 'error' : 'success'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="sv-rp__notice sv-rp__notice--' . esc_attr( $type ) . '">' . esc_html( sanitize_text_field( wp_unslash( $_GET['svr_msg'] ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	/** Bulk actions (GET form submit from core JS). Runs on admin_init so redirects work. */
	public static function handle_bulk() {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $page, array( 'sv-orders', 'sv-subscriptions', 'sv-coupons' ), true ) ) {
			return;
		}
		if ( empty( $_GET['svr_bulk_action'] ) || empty( $_GET['svr_ids'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sv_replica_bulk' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['svr_bulk_action'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$ids    = array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_GET['svr_ids'] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $ids ) {
			return;
		}
		$done = 0;
		if ( $page === 'sv-orders' && $action === 'trash' && function_exists( 'wc_get_order' ) ) {
			foreach ( $ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order && $order->delete( false ) ) {
					$done++;
				}
			}
			self::bust_order_counts();
			$msg = sprintf( _n( '%d order moved to trash.', '%d orders moved to trash.', $done, 'skillzversity-lms' ), $done );
		} elseif ( $page === 'sv-subscriptions' && in_array( $action, array( 'pending', 'cancel', 'active', 'hold' ), true ) ) {
			foreach ( $ids as $id ) {
				if ( self::set_sub_status( $id, $action ) ) {
					$done++;
				}
			}
			$msg = sprintf( _n( '%d subscription updated.', '%d subscriptions updated.', $done, 'skillzversity-lms' ), $done );
		} elseif ( $page === 'sv-coupons' && in_array( $action, array( 'active', 'inactive', 'trash' ), true ) ) {
			foreach ( $ids as $id ) {
				if ( get_post_type( $id ) !== 'shop_coupon' ) {
					continue;
				}
				if ( $action === 'trash' ) {
					$ok = (bool) wp_trash_post( $id );
				} else {
					$ok = (bool) wp_update_post( array( 'ID' => $id, 'post_status' => $action === 'active' ? 'publish' : 'draft' ) );
				}
				if ( $ok ) {
					$done++;
				}
			}
			$msg = sprintf( _n( '%d coupon updated.', '%d coupons updated.', $done, 'skillzversity-lms' ), $done );
		} else {
			return;
		}
		$args = array();
		foreach ( array( 'page', 'search', 'status', 'payment_status', 'date_from', 'date_to', 'type', 'applies_to', 'orderby', 'order', 'paged' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && $_GET[ $key ] !== '' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		$args['svr_msg'] = $msg;
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function person_html( $user_id, $fallback_name = '', $fallback_email = '' ) {
		$user = $user_id ? get_userdata( (int) $user_id ) : null;
		if ( $user ) {
			$url = add_query_arg( array( 'page' => 'sv-students', 'user_id' => (int) $user->ID ), admin_url( 'admin.php' ) );
			return '<span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 32 ) . '<span><a class="sv-rp__person-name" href="' . esc_url( $url ) . '">' . esc_html( $user->display_name ) . '</a><br><span class="sv-rp__muted">' . esc_html( $user->user_email ) . '</span></span></span>';
		}
		$name = trim( $fallback_name ) !== '' ? trim( $fallback_name ) : __( 'Guest', 'skillzversity-lms' );
		$initials = '';
		foreach ( preg_split( '/\s+/', $name ) as $part ) {
			$initials .= mb_strtoupper( mb_substr( $part, 0, 1 ) );
			if ( mb_strlen( $initials ) >= 2 ) {
				break;
			}
		}
		return '<span class="sv-rp__person"><span class="sv-rp__avatar sv-rp__avatar--initials" style="width:32px;height:32px;background:#8a94a6">' . esc_html( $initials ? $initials : '?' ) . '</span><span><span class="sv-rp__person-name">' . esc_html( $name ) . '</span>' . ( $fallback_email ? '<br><span class="sv-rp__muted">' . esc_html( $fallback_email ) . '</span>' : '' ) . '</span></span>';
	}

	// =====================================================================
	// Orders — status mapping
	// =====================================================================

	/** Tutor order status from a Woo status (without wc- prefix). */
	public static function order_status_label( $woo_status ) {
		switch ( $woo_status ) {
			case 'completed':
				return 'completed';
			case 'cancelled':
				return 'cancelled';
			case 'refunded':
				return 'refunded';
			case 'pending':
				return 'pending';
			case 'trash':
				return 'trash';
			default:
				return 'incomplete';
		}
	}

	/** Tutor payment status from a Woo status + refund flag. */
	public static function payment_status_label( $woo_status, $has_refund = false ) {
		if ( $woo_status === 'refunded' ) {
			return 'refunded';
		}
		if ( $has_refund ) {
			return 'partially_refunded';
		}
		if ( in_array( $woo_status, array( 'processing', 'completed' ), true ) ) {
			return 'paid';
		}
		if ( $woo_status === 'failed' ) {
			return 'failed';
		}
		if ( $woo_status === 'pending' ) {
			return 'pending';
		}
		return 'unpaid';
	}

	private static function payment_badge( $label ) {
		$map = array(
			'paid'               => array( __( 'Paid', 'skillzversity-lms' ), 'green' ),
			'unpaid'             => array( __( 'Unpaid', 'skillzversity-lms' ), 'red' ),
			'failed'             => array( __( 'Failed', 'skillzversity-lms' ), 'red' ),
			'refunded'           => array( __( 'Refunded', 'skillzversity-lms' ), 'purple' ),
			'partially_refunded' => array( __( 'Partially Refunded', 'skillzversity-lms' ), 'purple' ),
			'pending'            => array( __( 'Pending', 'skillzversity-lms' ), 'amber' ),
		);
		$row = $map[ $label ] ?? array( ucwords( str_replace( '_', ' ', $label ) ), 'grey' );
		return SV_Replica_Core::badge( $row[0], $row[1] );
	}

	/** Woo statuses (wc- prefixed) for a Tutor status filter value. */
	private static function woo_statuses_for( $tutor_status ) {
		switch ( $tutor_status ) {
			case 'completed':
				return array( 'wc-completed' );
			case 'cancelled':
				return array( 'wc-cancelled' );
			case 'pending':
				return array( 'wc-pending' );
			case 'trash':
				return array( 'trash' );
			case 'incomplete':
				return array( 'wc-processing', 'wc-on-hold', 'wc-failed', 'wc-refunded' );
			default:
				return array( 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed' );
		}
	}

	public static function bust_order_counts() {
		delete_transient( 'svr_order_counts' );
		delete_transient( 'sv_replica_orders_attention' );
	}

	// =====================================================================
	// Orders — optimized HPOS query
	// =====================================================================

	/** SQL fragment restricting wc_orders alias `o` to LMS orders. */
	private static function lms_order_where() {
		global $wpdb;
		$product_ids = class_exists( 'SV_P2A_Core' ) ? SV_P2A_Core::lms_product_ids() : array();
		$clauses = array();
		if ( $product_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
			$clauses[] = $wpdb->prepare(
				"EXISTS (SELECT 1 FROM {$wpdb->prefix}woocommerce_order_items oi INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oim.order_item_id = oi.order_item_id AND oim.meta_key IN ('_product_id','_variation_id') WHERE oi.order_id = o.id AND oi.order_item_type = 'line_item' AND oim.meta_value IN ({$placeholders}))", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$product_ids
			);
		}
		$clauses[] = "EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_orders_meta om WHERE om.order_id = o.id AND om.meta_key = '_sv_tutor_order_id')";
		return '(' . implode( ' OR ', $clauses ) . ')';
	}

	/** Counted status + payment counts for LMS orders (transient-cached 5 min). */
	private static function order_counts() {
		$cached = get_transient( 'svr_order_counts' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$lms = self::lms_order_where();
		$rows = $wpdb->get_results( "SELECT o.status, COUNT(*) AS c FROM {$wpdb->prefix}wc_orders o WHERE o.type = 'shop_order' AND {$lms} GROUP BY o.status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_woo = array();
		foreach ( (array) $rows as $row ) {
			$by_woo[ str_replace( 'wc-', '', $row->status ) ] = (int) $row->c;
		}
		$partial = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT o.id) FROM {$wpdb->prefix}wc_orders o INNER JOIN {$wpdb->prefix}wc_orders r ON r.parent_order_id = o.id AND r.type = 'shop_order_refund' WHERE o.type = 'shop_order' AND o.status <> 'wc-refunded' AND o.status <> 'trash' AND {$lms}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$get = static function ( $key ) use ( $by_woo ) {
			return $by_woo[ $key ] ?? 0;
		};
		$all = $get( 'pending' ) + $get( 'processing' ) + $get( 'on-hold' ) + $get( 'completed' ) + $get( 'cancelled' ) + $get( 'refunded' ) + $get( 'failed' );
		$counts = array(
			'status'  => array(
				'all'        => $all,
				'incomplete' => $get( 'processing' ) + $get( 'on-hold' ) + $get( 'failed' ) + $get( 'refunded' ),
				'completed'  => $get( 'completed' ),
				'cancelled'  => $get( 'cancelled' ),
				'trash'      => $get( 'trash' ),
				'pending'    => $get( 'pending' ),
			),
			'payment' => array(
				'paid'               => $get( 'processing' ) + $get( 'completed' ),
				'unpaid'             => $get( 'pending' ) + $get( 'on-hold' ) + $get( 'failed' ),
				'failed'             => $get( 'failed' ),
				'refunded'           => $get( 'refunded' ),
				'partially_refunded' => $partial,
				'pending'            => $get( 'pending' ),
			),
		);
		set_transient( 'svr_order_counts', $counts, 5 * MINUTE_IN_SECONDS );
		return $counts;
	}

	/**
	 * One optimized query (+ COUNT) for the orders list.
	 * @return array{rows:object[], total:int}
	 */
	private static function query_orders( $args ) {
		global $wpdb;
		$where  = array( "o.type = 'shop_order'", self::lms_order_where() );
		$params = array();

		$statuses = self::woo_statuses_for( $args['status'] );
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$where[] = "o.status IN ({$placeholders})";
		$params = array_merge( $params, $statuses );

		switch ( $args['payment_status'] ) {
			case 'paid':
				$where[] = "o.status IN ('wc-processing','wc-completed')";
				break;
			case 'unpaid':
				$where[] = "o.status IN ('wc-pending','wc-on-hold','wc-failed')";
				break;
			case 'failed':
				$where[] = "o.status = 'wc-failed'";
				break;
			case 'refunded':
				$where[] = "o.status = 'wc-refunded'";
				break;
			case 'pending':
				$where[] = "o.status = 'wc-pending'";
				break;
			case 'partially_refunded':
				$where[] = "o.status <> 'wc-refunded' AND EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_orders r WHERE r.parent_order_id = o.id AND r.type = 'shop_order_refund')";
				break;
		}

		if ( $args['date_from'] ) {
			$where[] = 'o.date_created_gmt >= %s';
			$params[] = $args['date_from'] . ' 00:00:00';
		}
		if ( $args['date_to'] ) {
			$where[] = 'o.date_created_gmt <= %s';
			$params[] = $args['date_to'] . ' 23:59:59';
		}

		$join = "LEFT JOIN {$wpdb->prefix}wc_order_addresses ba ON ba.order_id = o.id AND ba.address_type = 'billing' LEFT JOIN {$wpdb->users} u ON u.ID = o.customer_id";
		if ( $args['search'] !== '' ) {
			if ( is_numeric( $args['search'] ) ) {
				$where[] = 'o.id = %d';
				$params[] = (int) $args['search'];
			} else {
				$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
				$where[] = "(ba.email LIKE %s OR ba.first_name LIKE %s OR ba.last_name LIKE %s OR CONCAT(ba.first_name, ' ', ba.last_name) LIKE %s OR u.display_name LIKE %s OR u.user_email LIKE %s)";
				$params = array_merge( $params, array( $like, $like, $like, $like, $like, $like ) );
			}
		}

		$where_sql = implode( ' AND ', $where );
		$orderby_map = array(
			'id'    => 'o.id',
			'date'  => 'o.date_created_gmt',
			'total' => 'o.total_amount',
		);
		$orderby = $orderby_map[ $args['orderby'] ] ?? 'o.date_created_gmt';
		$order = $args['order'] === 'asc' ? 'ASC' : 'DESC';

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders o {$join} WHERE {$where_sql}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT o.id, o.status, o.total_amount, o.currency, o.customer_id, o.payment_method_title, o.date_created_gmt,
				ba.first_name AS billing_first, ba.last_name AS billing_last, ba.email AS billing_email,
				EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_orders r WHERE r.parent_order_id = o.id AND r.type = 'shop_order_refund') AS has_refund
			 FROM {$wpdb->prefix}wc_orders o {$join} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			array_merge( $params, array( self::PER_PAGE, ( $args['paged'] - 1 ) * self::PER_PAGE ) )
		) );
		return array( 'rows' => (array) $rows, 'total' => $total );
	}

	// =====================================================================
	// Orders — list page
	// =====================================================================

	public static function page_orders() {
		self::guard();
		if ( ! function_exists( 'wc_get_order' ) ) {
			self::woo_missing( __( 'Orders', 'skillzversity-lms' ) );
			return;
		}
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $order_id ) {
			if ( ! empty( $_GET['invoice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				self::order_invoice( $order_id );
			} else {
				self::order_detail( $order_id );
			}
			return;
		}

		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$payment = isset( $_GET['payment_status'] ) ? sanitize_key( wp_unslash( $_GET['payment_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from    = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$to      = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = isset( $_GET['order'] ) && sanitize_key( wp_unslash( $_GET['order'] ) ) === 'asc' ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, array( 'all', 'incomplete', 'completed', 'cancelled', 'trash', 'pending' ), true ) ) {
			$status = 'all';
		}
		if ( ! in_array( $payment, array( '', 'paid', 'unpaid', 'failed', 'refunded', 'partially_refunded', 'pending' ), true ) ) {
			$payment = '';
		}
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : '';
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : '';

		$result = self::query_orders( array(
			'status'         => $status,
			'payment_status' => $payment,
			'search'         => $search,
			'date_from'      => $from,
			'date_to'        => $to,
			'paged'          => $paged,
			'orderby'        => $orderby,
			'order'          => $order,
		) );
		$counts = self::order_counts();
		$has_filters = $status !== 'all' || $payment !== '' || $from !== '' || $to !== '';

		// Batch-load users for avatars.
		$user_ids = array();
		foreach ( $result['rows'] as $row ) {
			if ( (int) $row->customer_id ) {
				$user_ids[] = (int) $row->customer_id;
			}
		}
		if ( $user_ids ) {
			get_users( array( 'include' => array_unique( $user_ids ) ) );
		}

		SV_Replica_Core::page_open( __( 'Orders', 'skillzversity-lms' ) );
		self::notice();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-orders">';
		wp_nonce_field( 'sv_replica_bulk' );

		ob_start();
		SV_Replica_Core::counted_select( 'status', $status, array(
			'all'        => array( __( 'All', 'skillzversity-lms' ), $counts['status']['all'] ),
			'incomplete' => array( __( 'Incomplete', 'skillzversity-lms' ), $counts['status']['incomplete'] ),
			'completed'  => array( __( 'Completed', 'skillzversity-lms' ), $counts['status']['completed'] ),
			'cancelled'  => array( __( 'Cancelled', 'skillzversity-lms' ), $counts['status']['cancelled'] ),
			'trash'      => array( __( 'Trash', 'skillzversity-lms' ), $counts['status']['trash'] ),
			'pending'    => array( __( 'Pending', 'skillzversity-lms' ), $counts['status']['pending'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'payment_status', $payment, array(
			''                   => array( __( 'All', 'skillzversity-lms' ), null ),
			'paid'               => array( __( 'Paid', 'skillzversity-lms' ), $counts['payment']['paid'] ),
			'unpaid'             => array( __( 'Unpaid', 'skillzversity-lms' ), $counts['payment']['unpaid'] ),
			'failed'             => array( __( 'Failed', 'skillzversity-lms' ), $counts['payment']['failed'] ),
			'refunded'           => array( __( 'Refunded', 'skillzversity-lms' ), $counts['payment']['refunded'] ),
			'partially_refunded' => array( __( 'Partially Refunded', 'skillzversity-lms' ), $counts['payment']['partially_refunded'] ),
			'pending'            => array( __( 'Pending', 'skillzversity-lms' ), $counts['payment']['pending'] ),
		), __( 'Payment Status', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_from', $from, __( 'From', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_to', $to, __( 'To', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		SV_Replica_Core::toolbar( array(
			'bulk'               => array( 'trash' => __( 'Trash', 'skillzversity-lms' ) ),
			'search'             => $search,
			'search_placeholder' => __( 'Search by order ID, name or email…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $has_filters,
		) );

		SV_Replica_Core::table_open( array(
			'id'     => array( __( 'ID', 'skillzversity-lms' ), true ),
			'name'   => array( __( 'Name', 'skillzversity-lms' ), false ),
			'date'   => array( __( 'Date', 'skillzversity-lms' ), true ),
			'method' => array( __( 'Method', 'skillzversity-lms' ), false ),
			'payment' => array( __( 'Payment Status', 'skillzversity-lms' ), false ),
			'status' => array( __( 'Status', 'skillzversity-lms' ), false ),
			'total'  => array( __( 'Total', 'skillzversity-lms' ), true ),
			'action' => array( __( 'Action', 'skillzversity-lms' ), false ),
		), $orderby, $order );

		if ( ! $result['rows'] ) {
			echo '<tr><td colspan="9">';
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Orders Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
			echo '</td></tr>';
		}
		foreach ( $result['rows'] as $row ) {
			$woo_status = str_replace( 'wc-', '', $row->status );
			$tutor_status = self::order_status_label( $woo_status );
			$pay_label = self::payment_status_label( $woo_status, (bool) $row->has_refund );
			$detail_url = add_query_arg( array( 'page' => 'sv-orders', 'order_id' => (int) $row->id ), admin_url( 'admin.php' ) );
			echo '<tr>';
			echo '<td><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $row->id ) . '"></td>';
			echo '<td><a href="' . esc_url( $detail_url ) . '">#' . esc_html( number_format_i18n( (int) $row->id ) ) . '</a></td>';
			echo '<td>' . self::person_html( (int) $row->customer_id, trim( $row->billing_first . ' ' . $row->billing_last ), $row->billing_email ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( strtotime( $row->date_created_gmt . ' UTC' ) ) ) . '</td>';
			echo '<td>' . esc_html( $row->payment_method_title ? $row->payment_method_title : '—' ) . '</td>';
			echo '<td>' . self::payment_badge( $pay_label ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . SV_Replica_Core::status_badge( $tutor_status ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( SV_Replica_Core::money( $row->total_amount ) ) . '</td>';
			echo '<td><a class="sv-rp__link" href="' . esc_url( $detail_url ) . '">' . esc_html__( 'Edit', 'skillzversity-lms' ) . '</a>';
			if ( $pay_label === 'paid' || $pay_label === 'partially_refunded' ) {
				echo ' <a class="sv-rp__link" href="' . esc_url( add_query_arg( 'invoice', '1', $detail_url ) ) . '">' . esc_html__( 'Invoice', 'skillzversity-lms' ) . '</a>';
			}
			echo '</td></tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $result['total'], self::PER_PAGE, $paged );
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	// =====================================================================
	// Orders — detail
	// =====================================================================

	/** Courses granted by one order line item (course, bundle members, or plan courses). @return int[] */
	private static function item_course_ids( $item ) {
		$product_id = $item->get_product_id();
		if ( ! $product_id ) {
			$legacy = (int) $item->get_meta( '_sv_course_id' );
			return $legacy ? array( $legacy ) : array();
		}
		$course_id = (int) get_post_meta( $product_id, '_sv_course_id', true );
		if ( $course_id ) {
			return array( $course_id );
		}
		$bundle_id = (int) get_post_meta( $product_id, '_sv_bundle_id', true );
		if ( $bundle_id && class_exists( 'SV_P2_Commerce' ) ) {
			return SV_P2_Commerce::bundle_courses( $bundle_id );
		}
		$plan_id = (int) get_post_meta( $product_id, '_sv_plan_id', true );
		if ( $plan_id && class_exists( 'SV_P2_Subscriptions' ) ) {
			return SV_P2_Subscriptions::plan_granted_course_ids( $plan_id );
		}
		return array();
	}

	/** All course IDs an order grants. @return int[] */
	private static function order_course_ids( $order ) {
		$ids = array();
		foreach ( $order->get_items() as $item ) {
			$ids = array_merge( $ids, self::item_course_ids( $item ) );
		}
		return array_values( array_unique( array_map( 'absint', $ids ) ) );
	}

	/** Is the course still covered for the user by another paid order or an active pass? */
	private static function course_covered_elsewhere( $user_id, $course_id, $exclude_order_id ) {
		if ( class_exists( 'SV_P2_Subscriptions' ) && SV_P2_Subscriptions::has_access( $user_id, $course_id ) ) {
			return true;
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$orders = wc_get_orders( array(
			'customer_id' => (int) $user_id,
			'status'      => array( 'processing', 'completed' ),
			'exclude'     => array( (int) $exclude_order_id ),
			'limit'       => -1,
		) );
		// Gift orders enrol the recipient, not the buyer (D-2): also
		// count paid orders that gifted this course to the user.
		$gift_orders = wc_get_orders( array(
			'status'     => array( 'processing', 'completed' ),
			'exclude'    => array( (int) $exclude_order_id ),
			'limit'      => -1,
			'meta_key'   => '_sv_gift_enrolled', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => (int) $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		) );
		foreach ( array_merge( (array) $orders, (array) $gift_orders ) as $other ) {
			if ( in_array( (int) $course_id, self::order_course_ids( $other ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** The user an order's grants enrol: gift recipient for gift orders, else the buyer. */
	private static function order_enrollee_id( $order ) {
		$gift_enrolled = (int) $order->get_meta( '_sv_gift_enrolled' );
		if ( $gift_enrolled ) {
			return $gift_enrolled;
		}
		$gift_email = (string) $order->get_meta( '_sv_gift_recipient' );
		if ( '' !== $gift_email && is_email( $gift_email ) ) {
			$recipient = get_user_by( 'email', $gift_email );
			if ( $recipient ) {
				return (int) $recipient->ID;
			}
		}
		return (int) $order->get_user_id();
	}

	/**
	 * Revoke access granted by an order (cancel / full refund): cancel its
	 * subscription passes and cancel enrollments no other paid order
	 * covers. D-2 (QA 2026-12-18): also called from WooCommerce status
	 * hooks (SV_WooCommerce::on_order_revoked) so gateway-initiated
	 * refunds revoke access too. Enrollments are set to 'cancelled'
	 * (not deleted) so the row and all progress survive; re-purchase
	 * reactivates them. Only enrollments this order could have granted
	 * (source woocommerce/gift/bundle/subscription) are revoked —
	 * manual, free and Tutor-migration grants predate the order and
	 * are not its to revoke.
	 * @return int[] revoked course IDs
	 */
	public static function revoke_order_access( $order ) {
		$user_id = self::order_enrollee_id( $order );
		if ( ! $user_id ) {
			return array();
		}
		// Cancel passes bought through this order (a pass extended by a later
		// order carries that order's ID, so it is left alone here).
		if ( class_exists( 'SV_P2_Subscriptions' ) ) {
			global $wpdb;
			$table = SV_DB::table( 'subscriptions' );
			$pass_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE order_id = %d AND status = 'active'", (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $pass_ids as $pass_id ) {
				SV_P2_Subscriptions::cancel_subscription( (int) $pass_id );
			}
		}
		$unenrolled = array();
		foreach ( self::order_course_ids( $order ) as $course_id ) {
			if ( self::course_covered_elsewhere( $user_id, $course_id, $order->get_id() ) ) {
				continue;
			}
			$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
			if ( ! $enrollment || 'cancelled' === (string) ( $enrollment->status ?? '' ) ) {
				continue;
			}
			if ( ! in_array( (string) ( $enrollment->source ?? '' ), array( 'woocommerce', 'gift', 'bundle', 'subscription' ), true ) ) {
				continue;
			}
			$result = SV_Enrollment::set_status( $user_id, $course_id, 'cancelled' );
			if ( true === $result ) {
				$unenrolled[] = $course_id;
			}
		}
		// Clear one-time grant flags so a later re-payment of this
		// order re-grants bundle/subscription access.
		foreach ( $order->get_items() as $item ) {
			$bundle_id = (int) get_post_meta( $item->get_product_id(), '_sv_bundle_id', true );
			if ( $bundle_id ) {
				$order->delete_meta_data( '_sv_p2_bundle_done_' . $bundle_id );
			}
			$plan_id = (int) get_post_meta( $item->get_product_id(), '_sv_plan_id', true );
			if ( $plan_id ) {
				$order->delete_meta_data( '_sv_p2_sub_done_' . $plan_id );
			}
		}
		$order->save();
		if ( $unenrolled ) {
			$order->add_order_note( sprintf(
				/* translators: %s: comma-separated course IDs */
				__( 'Skillzversity: access revoked for course(s) %s (refund/cancel). Progress preserved; re-purchase reactivates.', 'skillzversity-lms' ),
				implode( ', ', $unenrolled )
			) );
		}
		return $unenrolled;
	}

	private static function order_detail( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			SV_Replica_Core::page_open( __( 'Orders', 'skillzversity-lms' ) );
			SV_Replica_Core::empty_state( __( 'Order not found.', 'skillzversity-lms' ) );
			SV_Replica_Core::page_close();
			return;
		}
		$woo_status = $order->get_status();
		$refunds = $order->get_refunds();
		$pay_label = self::payment_status_label( $woo_status, ! empty( $refunds ) );
		$tutor_status = self::order_status_label( $woo_status );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id, 'orderby' => 'date_created', 'order' => 'DESC' ) );
		$updated_by = '';
		if ( $notes ) {
			$author = get_userdata( (int) $notes[0]->added_by );
			$updated_by = $author ? $author->display_name : __( 'System', 'skillzversity-lms' );
		}
		$modified = $order->get_date_modified();
		$student = $order->get_user();
		$remaining = max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() );
		$is_paid = in_array( $pay_label, array( 'paid', 'partially_refunded' ), true );

		$actions = '';
		if ( $is_paid ) {
			$actions .= '<a class="sv-rp__btn sv-rp__btn--outline" href="' . esc_url( add_query_arg( array( 'page' => 'sv-orders', 'order_id' => $order_id, 'invoice' => '1' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Invoice', 'skillzversity-lms' ) . '</a> ';
		}
		if ( ! in_array( $woo_status, array( 'cancelled', 'refunded', 'trash' ), true ) ) {
			$actions .= '<button type="button" class="sv-rp__btn sv-rp__btn--danger" data-svr-action="svr_order_cancel" data-id="' . esc_attr( $order_id ) . '" data-confirm="' . esc_attr__( 'Cancel this order? The student loses access to its courses unless another paid order covers them.', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Cancel Order', 'skillzversity-lms' ) . '</button>';
		}

		SV_Replica_Core::page_open( sprintf( __( 'Order #%s', 'skillzversity-lms' ), $order->get_order_number() ), $actions );
		self::notice();
		echo '<p><a class="sv-rp__back" href="' . esc_url( admin_url( 'admin.php?page=sv-orders' ) ) . '">&larr; ' . esc_html__( 'Back to Orders', 'skillzversity-lms' ) . '</a></p>';
		echo '<p class="sv-rp__meta-line">' . self::payment_badge( $pay_label ) . ' ' . SV_Replica_Core::status_badge( $tutor_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $modified ) {
			echo ' <span class="sv-rp__muted">' . esc_html( $updated_by ? sprintf( __( 'Updated by %1$s at %2$s', 'skillzversity-lms' ), $updated_by, SV_Replica_Core::date_fmt( $modified->getTimestamp() ) ) : sprintf( __( 'Updated at %s', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( $modified->getTimestamp() ) ) ) . '</span>';
		}
		echo '</p>';

		echo '<div class="sv-rp__grid"><div>';

		// Order Summary.
		SV_Replica_Core::card_open( __( 'Order Summary', 'skillzversity-lms' ) );
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$thumb = '';
			if ( $product ) {
				$image_id = $product->get_image_id();
				if ( $image_id ) {
					$thumb = wp_get_attachment_image( $image_id, array( 64, 40 ), false, array( 'class' => 'sv-rp__thumb' ) );
				}
			}
			$course_ids = self::item_course_ids( $item );
			$bundle_id = $item->get_product_id() ? (int) get_post_meta( $item->get_product_id(), '_sv_bundle_id', true ) : 0;
			echo '<div class="svr-order-item">' . $thumb; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="svr-order-item-main"><strong>' . esc_html( $item->get_name() ) . '</strong>';
			if ( $bundle_id ) {
				echo ' ' . SV_Replica_Core::badge( sprintf( _n( '%d Course', '%d Courses', count( $course_ids ), 'skillzversity-lms' ), count( $course_ids ) ), 'purple' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			if ( $course_ids ) {
				$names = array();
				foreach ( $course_ids as $cid ) {
					$title = get_the_title( $cid );
					if ( $title ) {
						$names[] = $title;
					}
				}
				if ( $names ) {
					echo '<br><span class="sv-rp__muted">' . esc_html( implode( ', ', $names ) ) . '</span>';
				}
			}
			echo '</div>';
			echo '<div class="svr-order-item-price">' . esc_html( SV_Replica_Core::money( $item->get_total() ) ) . '<br><span class="sv-rp__muted">' . esc_html( sprintf( __( 'Qty %d', 'skillzversity-lms' ), $item->get_quantity() ) ) . '</span></div>';
			echo '</div>';
		}
		SV_Replica_Core::card_close();

		// Student.
		SV_Replica_Core::card_open( __( 'Student', 'skillzversity-lms' ) );
		echo self::person_html( $student ? (int) $student->ID : 0, trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ), $order->get_billing_email() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$billing = $order->get_formatted_billing_address();
		echo '<dl><div class="sv-rp__kv"><dt>' . esc_html__( 'Email', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $order->get_billing_email() ? $order->get_billing_email() : '—' ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Billing Address', 'skillzversity-lms' ) . '</dt><dd>' . ( $billing ? wp_kses_post( $billing ) : '—' ) . '</dd></div></dl>';
		SV_Replica_Core::card_close();

		// Notes.
		SV_Replica_Core::card_open( __( 'Notes', 'skillzversity-lms' ) );
		if ( $notes ) {
			foreach ( $notes as $note ) {
				$author = get_userdata( (int) $note->added_by );
				echo '<div class="svr-note"><p>' . esc_html( $note->content ) . '</p><p class="sv-rp__muted">' . esc_html( sprintf( __( '%1$s · %2$s', 'skillzversity-lms' ), $author ? $author->display_name : __( 'System', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( strtotime( $note->date_created . ' UTC' ) ) ) ) . ( $note->customer_note ? ' · ' . esc_html__( 'Customer note', 'skillzversity-lms' ) : '' ) . '</p></div>';
			}
		} else {
			echo '<p class="sv-rp__muted">' . esc_html__( 'No notes yet.', 'skillzversity-lms' ) . '</p>';
		}
		echo '<div class="svr-note-form"><textarea class="sv-rp__input" id="svr-order-note-text" rows="3" placeholder="' . esc_attr__( 'Add a note…', 'skillzversity-lms' ) . '"></textarea>';
		echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-order-note="' . esc_attr( $order_id ) . '">' . esc_html__( 'Add Note', 'skillzversity-lms' ) . '</button></div>';
		SV_Replica_Core::card_close();

		echo '</div><div>';

		// Payment.
		SV_Replica_Core::card_open( __( 'Payment', 'skillzversity-lms' ) );
		echo '<p>' . self::payment_badge( $pay_label ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$item_count = 0;
		foreach ( $order->get_items() as $item ) {
			$item_count += (int) $item->get_quantity();
		}
		echo '<dl>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html( sprintf( __( 'Subtotal (%s)', 'skillzversity-lms' ), sprintf( _n( '%d Item', '%d Items', $item_count, 'skillzversity-lms' ), $item_count ) ) ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_subtotal() ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Discount', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_discount_total() ) ) . '</dd></div>';
		if ( (float) $order->get_total_refunded() > 0 ) {
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Refunded', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_total_refunded() ) ) . '</dd></div>';
		}
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Total Paid', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $is_paid ? $order->get_total() : 0 ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Order Total', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_total() ) ) . '</dd></div>';
		echo '</dl>';
		if ( $remaining > 0 && ! in_array( $woo_status, array( 'cancelled', 'trash' ), true ) ) {
			echo '<p><button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-open-modal="svr-refund-modal">' . esc_html__( 'Refund', 'skillzversity-lms' ) . '</button></p>';
		}
		SV_Replica_Core::card_close();

		// Payment Method.
		SV_Replica_Core::card_open( __( 'Payment Method', 'skillzversity-lms' ) );
		echo '<dl><div class="sv-rp__kv"><dt>' . esc_html__( 'Gateway', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $order->get_payment_method_title() ? $order->get_payment_method_title() : __( 'Manual', 'skillzversity-lms' ) ) . '</dd></div>';
		if ( $order->get_transaction_id() ) {
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Transaction ID', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $order->get_transaction_id() ) . '</dd></div>';
		}
		$date_paid = $order->get_date_paid();
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Paid On', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $date_paid ? SV_Replica_Core::date_fmt( $date_paid->getTimestamp() ) : '—' ) . '</dd></div></dl>';
		SV_Replica_Core::card_close();

		// Order activities.
		SV_Replica_Core::card_open( __( 'Order Activities', 'skillzversity-lms' ) );
		if ( $notes ) {
			echo '<div class="sv-rp__timeline">';
			foreach ( $notes as $note ) {
				$author = get_userdata( (int) $note->added_by );
				echo '<div class="sv-rp__timeline-item"><span class="sv-rp__timeline-dot"></span><div><p>' . esc_html( $note->content ) . '</p><p class="sv-rp__muted">' . esc_html( sprintf( __( '%1$s · %2$s', 'skillzversity-lms' ), $author ? $author->display_name : __( 'System', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( strtotime( $note->date_created . ' UTC' ) ) ) ) . '</p></div></div>';
			}
			echo '</div>';
		} else {
			echo '<p class="sv-rp__muted">' . esc_html__( 'No activity yet.', 'skillzversity-lms' ) . '</p>';
		}
		echo '<div class="svr-note-form"><textarea class="sv-rp__input" id="svr-order-comment-text" rows="3" placeholder="' . esc_attr__( 'Write a comment…', 'skillzversity-lms' ) . '"></textarea>';
		echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-order-comment="' . esc_attr( $order_id ) . '">' . esc_html__( 'Post', 'skillzversity-lms' ) . '</button></div>';
		SV_Replica_Core::card_close();

		echo '</div></div>';

		// Refund modal.
		?>
		<div class="sv-rp__modal-backdrop" id="svr-refund-modal" hidden>
			<div class="sv-rp__modal sv-rp__modal--sm" role="dialog" aria-modal="true" aria-labelledby="svr-refund-title">
				<h3 id="svr-refund-title"><?php esc_html_e( 'Refund Order', 'skillzversity-lms' ); ?></h3>
				<div class="sv-rp__field">
					<label for="svr-refund-amount"><?php esc_html_e( 'Refund amount', 'skillzversity-lms' ); ?></label>
					<input type="number" id="svr-refund-amount" min="0.01" step="0.01" max="<?php echo esc_attr( $remaining ); ?>" value="<?php echo esc_attr( $remaining ); ?>">
					<span class="sv-rp__hint"><?php echo esc_html( sprintf( __( 'Maximum refundable: %s. A full refund revokes course access from this order.', 'skillzversity-lms' ), SV_Replica_Core::money( $remaining ) ) ); ?></span>
				</div>
				<div class="sv-rp__field">
					<label for="svr-refund-reason"><?php esc_html_e( 'Reason (optional)', 'skillzversity-lms' ); ?></label>
					<input type="text" id="svr-refund-reason">
				</div>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--danger" id="svr-refund-confirm" data-order-id="<?php echo esc_attr( $order_id ); ?>"><?php esc_html_e( 'Refund', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		SV_Replica_Core::page_close();
	}

	// =====================================================================
	// Orders — invoice
	// =====================================================================

	private static function order_invoice( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			SV_Replica_Core::page_open( __( 'Invoice', 'skillzversity-lms' ) );
			SV_Replica_Core::empty_state( __( 'Order not found.', 'skillzversity-lms' ) );
			SV_Replica_Core::page_close();
			return;
		}
		$prefix  = (string) SV_Replica_Core::settings_get( 'invoice_prefix', 'SV-INV-' );
		$company = (string) SV_Replica_Core::settings_get( 'invoice_company', get_bloginfo( 'name' ) );
		$address = (string) SV_Replica_Core::settings_get( 'invoice_address', '' );
		$invoice_no = $prefix . $order->get_order_number();
		$created = $order->get_date_created();

		$actions = '<button type="button" class="sv-rp__btn sv-rp__btn--primary" onclick="window.print()">' . esc_html__( 'Print Invoice', 'skillzversity-lms' ) . '</button>';
		SV_Replica_Core::page_open( sprintf( __( 'Invoice %s', 'skillzversity-lms' ), $invoice_no ), $actions );
		echo '<p class="svr-no-print"><a class="sv-rp__back" href="' . esc_url( add_query_arg( array( 'page' => 'sv-orders', 'order_id' => $order_id ), admin_url( 'admin.php' ) ) ) . '">&larr; ' . esc_html__( 'Back to Order', 'skillzversity-lms' ) . '</a></p>';

		echo '<div class="svr-invoice">';
		echo '<div class="svr-invoice-head"><div><h2>' . esc_html( $company ) . '</h2>';
		if ( $address ) {
			echo '<p>' . nl2br( esc_html( $address ) ) . '</p>';
		}
		echo '</div><div class="svr-invoice-meta"><p><strong>' . esc_html__( 'Invoice', 'skillzversity-lms' ) . '</strong> ' . esc_html( $invoice_no ) . '</p>';
		echo '<p>' . esc_html__( 'Order', 'skillzversity-lms' ) . ' #' . esc_html( $order->get_order_number() ) . '</p>';
		echo '<p>' . esc_html__( 'Date', 'skillzversity-lms' ) . ': ' . esc_html( $created ? SV_Replica_Core::date_fmt( $created->getTimestamp() ) : '—' ) . '</p></div></div>';

		echo '<div class="svr-invoice-billto"><h3>' . esc_html__( 'Billed To', 'skillzversity-lms' ) . '</h3>';
		echo '<p>' . esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ) . '<br>' . esc_html( $order->get_billing_email() ) . '</p>';
		$billing = $order->get_formatted_billing_address();
		if ( $billing ) {
			echo '<p>' . wp_kses_post( $billing ) . '</p>';
		}
		echo '</div>';

		echo '<table class="svr-invoice-items"><thead><tr><th>' . esc_html__( 'Item', 'skillzversity-lms' ) . '</th><th>' . esc_html__( 'Qty', 'skillzversity-lms' ) . '</th><th>' . esc_html__( 'Amount', 'skillzversity-lms' ) . '</th></tr></thead><tbody>';
		foreach ( $order->get_items() as $item ) {
			echo '<tr><td>' . esc_html( $item->get_name() ) . '</td><td>' . esc_html( $item->get_quantity() ) . '</td><td>' . esc_html( SV_Replica_Core::money( $item->get_total() ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<div class="svr-invoice-totals">';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Subtotal', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_subtotal() ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Discount', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_discount_total() ) ) . '</dd></div>';
		if ( (float) $order->get_total_refunded() > 0 ) {
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Refunded', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_total_refunded() ) ) . '</dd></div>';
		}
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Total', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( $order->get_total() ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Payment Method', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $order->get_payment_method_title() ? $order->get_payment_method_title() : __( 'Manual', 'skillzversity-lms' ) ) . '</dd></div>';
		echo '</div>';
		echo '<p class="svr-invoice-thanks">' . esc_html__( 'Thank you for learning with Skillzversity.', 'skillzversity-lms' ) . '</p>';
		echo '</div>';
		SV_Replica_Core::page_close();
	}

	// =====================================================================
	// Orders — AJAX
	// =====================================================================

	private static function ajax_order() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$order_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$order = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			SV_Replica_Core::json_err( __( 'Order not found.', 'skillzversity-lms' ), 404 );
		}
		return $order;
	}

	public static function ajax_order_cancel() {
		$order = self::ajax_order();
		if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'trash' ), true ) ) {
			SV_Replica_Core::json_err( __( 'This order cannot be cancelled.', 'skillzversity-lms' ) );
		}
		$order->update_status( 'cancelled', __( 'Order cancelled from the LMS Orders screen.', 'skillzversity-lms' ) );
		$unenrolled = self::revoke_order_access( $order );
		self::bust_order_counts();
		SV_Replica_Core::json_ok( array( 'reload' => true, 'unenrolled' => $unenrolled ), __( 'Order cancelled.', 'skillzversity-lms' ) );
	}

	public static function ajax_order_refund() {
		$order = self::ajax_order();
		$amount = isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$remaining = max( 0, (float) $order->get_total() - (float) $order->get_total_refunded() );
		if ( $amount <= 0 || $amount > $remaining + 0.001 ) {
			SV_Replica_Core::json_err( sprintf( __( 'Enter an amount up to %s.', 'skillzversity-lms' ), SV_Replica_Core::money( $remaining ) ) );
		}
		if ( in_array( $order->get_status(), array( 'cancelled', 'trash' ), true ) ) {
			SV_Replica_Core::json_err( __( 'This order cannot be refunded.', 'skillzversity-lms' ) );
		}
		$gateway_refund = false;
		$gateway = $order->get_payment_method() && function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways()[ $order->get_payment_method() ] ?? null : null;
		if ( $gateway && $gateway->supports( 'refunds' ) && $order->get_transaction_id() ) {
			$gateway_refund = true;
		}
		$refund = wc_create_refund( array(
			'order_id'       => $order->get_id(),
			'amount'         => $amount,
			'reason'         => $reason,
			'refund_payment' => $gateway_refund,
		) );
		if ( is_wp_error( $refund ) ) {
			SV_Replica_Core::json_err( $refund->get_error_message() );
		}
		$order = wc_get_order( $order->get_id() );
		$fully = $order && ( (float) $order->get_total() - (float) $order->get_total_refunded() ) <= 0.001;
		$unenrolled = array();
		if ( $fully ) {
			if ( $order->get_status() !== 'refunded' ) {
				$order->update_status( 'refunded', __( 'Order fully refunded from the LMS Orders screen.', 'skillzversity-lms' ) );
			}
			$unenrolled = self::revoke_order_access( $order );
		}
		self::bust_order_counts();
		SV_Replica_Core::json_ok( array( 'reload' => true, 'unenrolled' => $unenrolled ), $gateway_refund ? __( 'Refund processed through the gateway.', 'skillzversity-lms' ) : __( 'Manual refund recorded.', 'skillzversity-lms' ) );
	}

	public static function ajax_order_note() {
		$order = self::ajax_order();
		$text = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( $text === '' ) {
			SV_Replica_Core::json_err( __( 'Write a note first.', 'skillzversity-lms' ) );
		}
		$order->add_order_note( $text, false, true );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Note added.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// Subscriptions (Phase 2 passes)
	// =====================================================================

	/** Effective pass status: active passes past expiry read as Expired. */
	public static function sub_effective_status( $row ) {
		$status = (string) $row->status;
		if ( $status === 'active' && strtotime( $row->expires_at ) <= strtotime( current_time( 'mysql' ) ) ) {
			return 'expired';
		}
		return $status;
	}

	/** Tutor type derived from plan scope: course|bundle|site_wide|category. */
	public static function plan_type( $plan_id ) {
		$plan_id = (int) $plan_id;
		if ( ! $plan_id || get_post_type( $plan_id ) !== 'sv_plan' ) {
			return 'course';
		}
		if ( SV_P2_Subscriptions::plan_all_access( $plan_id ) ) {
			return 'site_wide';
		}
		$categories = get_post_meta( $plan_id, '_sv_plan_category_ids', true );
		if ( is_array( $categories ) && array_filter( array_map( 'absint', $categories ) ) ) {
			return 'category';
		}
		return count( SV_P2_Subscriptions::plan_courses( $plan_id ) ) > 1 ? 'bundle' : 'course';
	}

	private static function plan_type_label( $type ) {
		$map = array(
			'course'    => __( 'Course', 'skillzversity-lms' ),
			'bundle'    => __( 'Bundle', 'skillzversity-lms' ),
			'site_wide' => __( 'Site-wide', 'skillzversity-lms' ),
			'category'  => __( 'Category-based', 'skillzversity-lms' ),
		);
		return $map[ $type ] ?? $type;
	}

	private static function plan_title( $plan_id ) {
		$title = get_the_title( (int) $plan_id );
		return $title ? $title : sprintf( __( 'Plan #%d', 'skillzversity-lms' ), (int) $plan_id );
	}

	/** Clear Phase 2's per-request access cache after direct pass writes. */
	private static function clear_sub_access_cache() {
		if ( class_exists( 'SV_P2_Subscriptions' ) && property_exists( 'SV_P2_Subscriptions', 'access_cache' ) ) {
			$prop = new ReflectionProperty( 'SV_P2_Subscriptions', 'access_cache' );
			$prop->setAccessible( true );
			$prop->setValue( null, array() );
		}
	}

	/** Expire subscription-sourced enrollments for a pass's plan courses (hold/pending). */
	private static function expire_sub_enrollments( $row ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		$enr = SV_DB::table( 'enrollments' );
		foreach ( SV_P2_Subscriptions::plan_granted_course_ids( (int) $row->plan_id ) as $course_id ) {
			$wpdb->update( $enr, array( 'expires_at' => $now ), array( 'user_id' => (int) $row->user_id, 'course_id' => $course_id, 'source' => 'subscription' ), array( '%s' ), array( '%d', '%d', '%s' ) );
		}
	}

	/** Status transitions. $action: pending|cancel|active|hold. */
	public static function set_sub_status( $sub_id, $action ) {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $sub_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return false;
		}
		switch ( $action ) {
			case 'cancel':
				return SV_P2_Subscriptions::cancel_subscription( (int) $sub_id );
			case 'hold':
			case 'pending':
				$status = $action === 'hold' ? 'on-hold' : 'pending';
				$wpdb->update( $table, array( 'status' => $status ), array( 'id' => (int) $sub_id ), array( '%s' ), array( '%d' ) );
				self::expire_sub_enrollments( $row );
				self::clear_sub_access_cache();
				return true;
			case 'active':
				$now = current_time( 'mysql' );
				$expires = $row->expires_at;
				if ( strtotime( $expires ) <= strtotime( $now ) ) {
					$expires = date( 'Y-m-d H:i:s', strtotime( $now ) + SV_P2_Subscriptions::plan_duration( (int) $row->plan_id ) * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
				}
				$wpdb->update( $table, array( 'status' => 'active', 'expires_at' => $expires, 'reminder_3d_sent' => 0, 'reminder_0d_sent' => 0 ), array( 'id' => (int) $sub_id ), array( '%s', '%s', '%d', '%d' ), array( '%d' ) );
				foreach ( SV_P2_Subscriptions::plan_granted_course_ids( (int) $row->plan_id ) as $course_id ) {
					SV_P2A_Core::enroll_with_expiry( (int) $row->user_id, $course_id, 'subscription', $expires );
				}
				self::clear_sub_access_cache();
				return true;
		}
		return false;
	}

	/** @return array counts keyed all|manual|pending|active|on_hold|expired|cancelled */
	private static function sub_counts() {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$now = current_time( 'mysql' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS all_c,
				SUM(order_id = 0) AS manual_c,
				SUM(status = 'pending') AS pending_c,
				SUM(status = 'active' AND expires_at > %s) AS active_c,
				SUM(status = 'on-hold') AS hold_c,
				SUM(status = 'expired' OR (status = 'active' AND expires_at <= %s)) AS expired_c,
				SUM(status = 'cancelled') AS cancelled_c
			 FROM {$table}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$now,
			$now
		) );
		return array(
			'all'       => (int) ( $row->all_c ?? 0 ),
			'manual'    => (int) ( $row->manual_c ?? 0 ),
			'pending'   => (int) ( $row->pending_c ?? 0 ),
			'active'    => (int) ( $row->active_c ?? 0 ),
			'on_hold'   => (int) ( $row->hold_c ?? 0 ),
			'expired'   => (int) ( $row->expired_c ?? 0 ),
			'cancelled' => (int) ( $row->cancelled_c ?? 0 ),
		);
	}

	public static function page_subscriptions() {
		self::guard();
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );

		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type    = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from    = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$to      = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = isset( $_GET['order'] ) && sanitize_key( wp_unslash( $_GET['order'] ) ) === 'asc' ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, array( 'all', 'manual', 'pending', 'active', 'on_hold', 'expired', 'cancelled' ), true ) ) {
			$status = 'all';
		}
		if ( ! in_array( $type, array( '', 'course', 'bundle', 'site_wide', 'category' ), true ) ) {
			$type = '';
		}
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : '';
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : '';
		$now  = current_time( 'mysql' );

		$where = array( '1=1' );
		$params = array();
		switch ( $status ) {
			case 'manual':
				$where[] = 's.order_id = 0';
				break;
			case 'pending':
				$where[] = "s.status = 'pending'";
				break;
			case 'active':
				$where[] = "s.status = 'active' AND s.expires_at > %s";
				$params[] = $now;
				break;
			case 'on_hold':
				$where[] = "s.status = 'on-hold'";
				break;
			case 'expired':
				$where[] = "(s.status = 'expired' OR (s.status = 'active' AND s.expires_at <= %s))";
				$params[] = $now;
				break;
			case 'cancelled':
				$where[] = "s.status = 'cancelled'";
				break;
		}
		if ( $type !== '' ) {
			$plan_ids = array();
			$plans = get_posts( array( 'post_type' => 'sv_plan', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) );
			foreach ( (array) $plans as $pid ) {
				if ( self::plan_type( $pid ) === $type ) {
					$plan_ids[] = (int) $pid;
				}
			}
			if ( $plan_ids ) {
				$where[] = 's.plan_id IN (' . implode( ',', array_fill( 0, count( $plan_ids ), '%d' ) ) . ')';
				$params = array_merge( $params, $plan_ids );
			} else {
				$where[] = '1=0';
			}
		}
		if ( $from ) {
			$where[] = 's.starts_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to ) {
			$where[] = 's.starts_at <= %s';
			$params[] = $to . ' 23:59:59';
		}
		if ( $search !== '' ) {
			if ( is_numeric( $search ) ) {
				$where[] = 's.id = %d';
				$params[] = (int) $search;
			} else {
				$like = '%' . $wpdb->esc_like( $search ) . '%';
				$where[] = '(u.display_name LIKE %s OR u.user_email LIKE %s OR p.post_title LIKE %s)';
				$params = array_merge( $params, array( $like, $like, $like ) );
			}
		}
		$where_sql = implode( ' AND ', $where );
		$join = "FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID = s.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = s.plan_id";
		$orderby_map = array( 'id' => 's.id', 'start' => 's.starts_at', 'end' => 's.expires_at' );
		$orderby_sql = $orderby_map[ $orderby ] ?? 's.id';
		$order_sql = $order === 'asc' ? 'ASC' : 'DESC';

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$join} WHERE {$where_sql}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.*, u.display_name, u.user_email, p.post_title AS plan_title {$join} WHERE {$where_sql} ORDER BY {$orderby_sql} {$order_sql} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		$counts = self::sub_counts();
		$has_filters = $status !== 'all' || $type !== '' || $from !== '' || $to !== '';

		$user_ids = array();
		foreach ( (array) $rows as $row ) {
			$user_ids[] = (int) $row->user_id;
		}
		if ( $user_ids ) {
			get_users( array( 'include' => array_unique( $user_ids ) ) );
		}
		$plans = get_posts( array( 'post_type' => 'sv_plan', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );

		$actions = '<a class="sv-rp__btn sv-rp__btn--outline" href="' . esc_url( add_query_arg( array( 'page' => 'sv-settings', 'tab' => 'subscriptions' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Manage Plans', 'skillzversity-lms' ) . '</a> ';
		$actions .= '<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-sub-add-modal">' . esc_html__( 'Add Subscription', 'skillzversity-lms' ) . '</button>';
		SV_Replica_Core::page_open( __( 'Subscriptions', 'skillzversity-lms' ), $actions );
		self::notice();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-subscriptions">';
		wp_nonce_field( 'sv_replica_bulk' );

		ob_start();
		SV_Replica_Core::counted_select( 'type', $type, array(
			''          => array( __( 'All Types', 'skillzversity-lms' ), null ),
			'course'    => array( __( 'Course', 'skillzversity-lms' ), null ),
			'bundle'    => array( __( 'Bundle', 'skillzversity-lms' ), null ),
			'site_wide' => array( __( 'Site-wide', 'skillzversity-lms' ), null ),
			'category'  => array( __( 'Category-based', 'skillzversity-lms' ), null ),
		), __( 'Type', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'status', $status, array(
			'all'       => array( __( 'All', 'skillzversity-lms' ), $counts['all'] ),
			'manual'    => array( __( 'Manual', 'skillzversity-lms' ), $counts['manual'] ),
			'pending'   => array( __( 'Pending', 'skillzversity-lms' ), $counts['pending'] ),
			'active'    => array( __( 'Active', 'skillzversity-lms' ), $counts['active'] ),
			'on_hold'   => array( __( 'On Hold', 'skillzversity-lms' ), $counts['on_hold'] ),
			'expired'   => array( __( 'Expired', 'skillzversity-lms' ), $counts['expired'] ),
			'cancelled' => array( __( 'Cancelled', 'skillzversity-lms' ), $counts['cancelled'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_from', $from, __( 'From', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_to', $to, __( 'To', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		SV_Replica_Core::toolbar( array(
			'bulk'               => array(
				'pending' => __( 'Pending', 'skillzversity-lms' ),
				'cancel'  => __( 'Cancel', 'skillzversity-lms' ),
				'active'  => __( 'Active', 'skillzversity-lms' ),
				'hold'    => __( 'Hold', 'skillzversity-lms' ),
			),
			'search'             => $search,
			'search_placeholder' => __( 'Search student, plan or ID…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $has_filters,
		) );

		SV_Replica_Core::table_open( array(
			'id'      => array( __( 'Subscription ID', 'skillzversity-lms' ), true ),
			'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
			'plan'    => array( __( 'Plan/Course', 'skillzversity-lms' ), false ),
			'start'   => array( __( 'Start Date', 'skillzversity-lms' ), true ),
			'end'     => array( __( 'End Date', 'skillzversity-lms' ), true ),
			'status'  => array( __( 'Status', 'skillzversity-lms' ), false ),
			'action'  => array( __( 'Action', 'skillzversity-lms' ), false ),
		), $orderby, $order );

		if ( ! $rows ) {
			echo '<tr><td colspan="8">';
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Subscriptions Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
			echo '</td></tr>';
		}
		foreach ( (array) $rows as $row ) {
			$effective = self::sub_effective_status( $row );
			$ptype = self::plan_type( (int) $row->plan_id );
			$plan_courses = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_courses( (int) $row->plan_id ) : array();
			$scope_text = $ptype === 'site_wide'
				? __( 'All courses', 'skillzversity-lms' )
				: ( count( $plan_courses ) === 1 ? get_the_title( $plan_courses[0] ) : sprintf( _n( '%d course', '%d courses', count( $plan_courses ), 'skillzversity-lms' ), count( $plan_courses ) ) );
			echo '<tr>';
			echo '<td><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $row->id ) . '"></td>';
			echo '<td>#' . esc_html( number_format_i18n( (int) $row->id ) ) . '</td>';
			echo '<td>' . self::person_html( (int) $row->user_id, $row->display_name ? $row->display_name : '', $row->user_email ? $row->user_email : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><strong>' . esc_html( $row->plan_title ? $row->plan_title : self::plan_title( (int) $row->plan_id ) ) . '</strong><br><span class="sv-rp__muted">' . esc_html( self::plan_type_label( $ptype ) . ( $scope_text ? ' · ' . $scope_text : '' ) ) . '</span></td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->starts_at ) ) . '</td>';
			echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->expires_at ) ) . '</td>';
			echo '<td>' . SV_Replica_Core::status_badge( $effective ) . ( (int) $row->order_id === 0 ? ' ' . SV_Replica_Core::badge( __( 'Manual', 'skillzversity-lms' ), 'grey' ) : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-expand="svr-sub-detail-' . esc_attr( $row->id ) . '">' . esc_html__( 'View', 'skillzversity-lms' ) . '</button></td>';
			echo '</tr>';
			// Detail expand row.
			echo '<tr class="sv-rp__hidden-row" id="svr-sub-detail-' . esc_attr( $row->id ) . '" hidden><td colspan="8">';
			echo '<div class="svr-sub-detail">';
			echo '<div><h4>' . esc_html__( 'Plan', 'skillzversity-lms' ) . '</h4>';
			echo '<dl>';
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Plan', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( self::plan_title( (int) $row->plan_id ) ) . '</dd></div>';
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Type', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( self::plan_type_label( $ptype ) ) . '</dd></div>';
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Price', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::money( SV_P2_Subscriptions::plan_price( (int) $row->plan_id ) ) ) . '</dd></div>';
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Duration', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( sprintf( __( '%d days', 'skillzversity-lms' ), SV_P2_Subscriptions::plan_duration( (int) $row->plan_id ) ) ) . '</dd></div>';
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Source', 'skillzversity-lms' ) . '</dt><dd>' . ( (int) $row->order_id ? '<a href="' . esc_url( add_query_arg( array( 'page' => 'sv-orders', 'order_id' => (int) $row->order_id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( sprintf( __( 'Order #%d', 'skillzversity-lms' ), (int) $row->order_id ) ) . '</a>' : esc_html__( 'Manual', 'skillzversity-lms' ) ) . '</dd></div>';
			echo '</dl>';
			if ( $plan_courses ) {
				echo '<p class="sv-rp__muted">' . esc_html( implode( ', ', array_filter( array_map( 'get_the_title', $plan_courses ) ) ) ) . '</p>';
			}
			echo '</div>';
			echo '<div><h4>' . esc_html__( 'Actions', 'skillzversity-lms' ) . '</h4>';
			echo '<div class="svr-sub-actions">';
			echo '<label>' . esc_html__( 'Extend by', 'skillzversity-lms' ) . ' <input type="number" class="sv-rp__input svr-days" min="1" value="30" id="svr-sub-days-' . esc_attr( $row->id ) . '"> ' . esc_html__( 'days', 'skillzversity-lms' ) . '</label> ';
			echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-sub-extend="' . esc_attr( $row->id ) . '">' . esc_html__( 'Extend', 'skillzversity-lms' ) . '</button>';
			echo '<div class="svr-sub-status-btns">';
			if ( $effective !== 'active' ) {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_sub_status" data-id="' . esc_attr( $row->id ) . '" data-status="active" data-reload="1">' . esc_html__( 'Activate', 'skillzversity-lms' ) . '</button> ';
			}
			if ( $effective === 'active' ) {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_sub_status" data-id="' . esc_attr( $row->id ) . '" data-status="hold" data-reload="1">' . esc_html__( 'Hold', 'skillzversity-lms' ) . '</button> ';
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_sub_status" data-id="' . esc_attr( $row->id ) . '" data-status="pending" data-reload="1">' . esc_html__( 'Pending', 'skillzversity-lms' ) . '</button> ';
			}
			if ( $effective !== 'cancelled' ) {
				echo '<button type="button" class="sv-rp__btn sv-rp__btn--danger sv-rp__btn--sm" data-svr-action="svr_sub_status" data-id="' . esc_attr( $row->id ) . '" data-status="cancel" data-confirm="' . esc_attr__( 'Cancel this subscription? Course access from this pass ends immediately.', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Cancel', 'skillzversity-lms' ) . '</button>';
			}
			echo '</div></div></div>';
			echo '</div></td></tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		echo '</form>';

		// Add Subscription modal.
		?>
		<div class="sv-rp__modal-backdrop" id="svr-sub-add-modal" hidden>
			<div class="sv-rp__modal" role="dialog" aria-modal="true" aria-labelledby="svr-sub-add-title">
				<h3 id="svr-sub-add-title"><?php esc_html_e( 'Add Subscription', 'skillzversity-lms' ); ?></h3>
				<?php if ( ! $plans ) : ?>
					<p><?php esc_html_e( 'No membership plans exist yet. Create one first, then grant it here.', 'skillzversity-lms' ); ?></p>
					<p><a class="sv-rp__btn sv-rp__btn--primary" href="<?php echo esc_url( add_query_arg( array( 'page' => 'sv-settings', 'tab' => 'subscriptions' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Manage Plans', 'skillzversity-lms' ); ?></a></p>
				<?php else : ?>
				<div class="sv-rp__field">
					<label for="svr-sub-student-search"><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></label>
					<input type="search" id="svr-sub-student-search" placeholder="<?php esc_attr_e( 'Search by name or email…', 'skillzversity-lms' ); ?>" autocomplete="off">
					<input type="hidden" id="svr-sub-student-id" value="">
					<div id="svr-sub-student-results" class="svr-search-results"></div>
					<span class="sv-rp__hint" id="svr-sub-student-picked"></span>
				</div>
				<div class="sv-rp__field">
					<label for="svr-sub-plan"><?php esc_html_e( 'Plan', 'skillzversity-lms' ); ?></label>
					<select id="svr-sub-plan">
						<?php foreach ( $plans as $plan ) : ?>
							<option value="<?php echo esc_attr( $plan->ID ); ?>"><?php echo esc_html( $plan->post_title . ' — ' . SV_Replica_Core::money( SV_P2_Subscriptions::plan_price( $plan->ID ) ) . ' · ' . sprintf( __( '%d days', 'skillzversity-lms' ), SV_P2_Subscriptions::plan_duration( $plan->ID ) ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="svr-two-col">
					<div class="sv-rp__field">
						<label for="svr-sub-start"><?php esc_html_e( 'Start date', 'skillzversity-lms' ); ?></label>
						<input type="date" id="svr-sub-start" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>">
					</div>
					<div class="sv-rp__field">
						<label for="svr-sub-end"><?php esc_html_e( 'End date (optional)', 'skillzversity-lms' ); ?></label>
						<input type="date" id="svr-sub-end" value="">
						<span class="sv-rp__hint"><?php esc_html_e( 'Leave empty to use the plan duration.', 'skillzversity-lms' ); ?></span>
					</div>
				</div>
				<?php endif; ?>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<?php if ( $plans ) : ?><button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-sub-create"><?php esc_html_e( 'Grant Subscription', 'skillzversity-lms' ); ?></button><?php endif; ?>
				</div>
			</div>
		</div>
		<?php
		SV_Replica_Core::page_close();
	}

	// =====================================================================
	// Subscriptions — AJAX
	// =====================================================================

	public static function ajax_sub_status() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$sub_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! in_array( $status, array( 'pending', 'cancel', 'active', 'hold' ), true ) || ! self::set_sub_status( $sub_id, $status ) ) {
			SV_Replica_Core::json_err( __( 'Subscription could not be updated.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Subscription updated.', 'skillzversity-lms' ) );
	}

	public static function ajax_sub_extend() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$sub_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$days = isset( $_POST['days'] ) ? max( 1, absint( $_POST['days'] ) ) : 30; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! SV_P2_Subscriptions::extend_subscription( $sub_id, $days ) ) {
			SV_Replica_Core::json_err( __( 'Subscription could not be extended.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), sprintf( __( 'Extended by %d days.', 'skillzversity-lms' ), $days ) );
	}

	public static function ajax_student_search() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( mb_strlen( $q ) < 2 ) {
			SV_Replica_Core::json_ok( array( 'students' => array() ) );
		}
		$users = get_users( array(
			'search'         => '*' . $q . '*',
			'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
			'number'         => 10,
			'orderby'        => 'display_name',
		) );
		$students = array();
		foreach ( (array) $users as $user ) {
			$students[] = array(
				'id'     => (int) $user->ID,
				'name'   => $user->display_name,
				'email'  => $user->user_email,
				'avatar' => SV_Replica_Core::avatar( $user, 28 ),
			);
		}
		SV_Replica_Core::json_ok( array( 'students' => $students ) );
	}

	public static function ajax_sub_create() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		global $wpdb;
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$plan_id = isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$start = isset( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$end = isset( $_POST['end'] ) ? sanitize_text_field( wp_unslash( $_POST['end'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			SV_Replica_Core::json_err( __( 'Select a student.', 'skillzversity-lms' ) );
		}
		if ( ! $plan_id || get_post_type( $plan_id ) !== 'sv_plan' ) {
			SV_Replica_Core::json_err( __( 'Select a plan.', 'skillzversity-lms' ) );
		}
		$start_ts = $start && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ? strtotime( $start . ' 00:00:00' ) : strtotime( current_time( 'mysql' ) );
		$end_ts = $end && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ? strtotime( $end . ' 23:59:59' ) : $start_ts + SV_P2_Subscriptions::plan_duration( $plan_id ) * DAY_IN_SECONDS;
		if ( $end_ts <= $start_ts ) {
			SV_Replica_Core::json_err( __( 'End date must be after the start date.', 'skillzversity-lms' ) );
		}
		$starts_at = date( 'Y-m-d H:i:s', $start_ts ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$expires_at = date( 'Y-m-d H:i:s', $end_ts ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$table = SV_DB::table( 'subscriptions' );
		$existing = SV_P2_Subscriptions::active_subscription( $user_id, $plan_id );
		if ( $existing && strtotime( $existing->expires_at ) > strtotime( current_time( 'mysql' ) ) ) {
			$expires_at = date( 'Y-m-d H:i:s', max( strtotime( $existing->expires_at ), $end_ts ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
			$wpdb->update( $table, array( 'expires_at' => $expires_at, 'reminder_3d_sent' => 0, 'reminder_0d_sent' => 0 ), array( 'id' => (int) $existing->id ), array( '%s', '%d', '%d' ), array( '%d' ) );
			$sub_id = (int) $existing->id;
		} else {
			$wpdb->insert( $table, array(
				'user_id'    => $user_id,
				'plan_id'    => $plan_id,
				'order_id'   => 0,
				'status'     => 'active',
				'starts_at'  => $starts_at,
				'expires_at' => $expires_at,
				'created_at' => current_time( 'mysql' ),
			), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );
			$sub_id = (int) $wpdb->insert_id;
		}
		if ( ! $sub_id ) {
			SV_Replica_Core::json_err( __( 'Subscription could not be created.', 'skillzversity-lms' ) );
		}
		foreach ( SV_P2_Subscriptions::plan_granted_course_ids( $plan_id ) as $course_id ) {
			SV_P2A_Core::enroll_with_expiry( $user_id, $course_id, 'subscription', $expires_at );
		}
		self::clear_sub_access_cache();
		SV_Replica_Core::json_ok( array( 'reload' => true, 'id' => $sub_id ), __( 'Subscription granted.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// Coupons — data layer
	// =====================================================================

	/** Normalized coupon data incl. legacy Phase 2 scope mapping. */
	public static function coupon_data( $coupon ) {
		$id = $coupon->get_id();
		$scope = (string) get_post_meta( $id, '_sv_coupon_scope', true );
		$items = get_post_meta( $id, '_sv_coupon_items', true );
		$items = is_array( $items ) ? array_values( array_filter( array_map( 'strval', $items ) ) ) : array();
		if ( $scope === '' || ! isset( self::coupon_scopes()[ $scope ] ) ) {
			// Legacy Phase 2 coupons: _sv_course_ids empty = all paid courses.
			$course_ids = array_map( 'absint', (array) get_post_meta( $id, '_sv_course_ids', true ) );
			$course_ids = array_values( array_filter( $course_ids ) );
			if ( $course_ids ) {
				$scope = 'specific';
				$items = array_map( static function ( $cid ) {
					return 'course:' . $cid;
				}, $course_ids );
			} else {
				$scope = 'all_courses';
				$items = array();
			}
		}
		$method = (string) get_post_meta( $id, '_sv_coupon_method', true );
		$method = $method === 'automatic' ? 'automatic' : 'code';
		$title = (string) get_post_meta( $id, '_sv_coupon_title', true );
		$type = $coupon->get_discount_type() === 'percent' ? 'percent' : 'amount';
		$expires = $coupon->get_date_expires();
		$post_status = get_post_status( $id );
		$status = $post_status === 'trash' ? 'trash' : ( $post_status !== 'publish' ? 'inactive' : ( $expires && $expires->getTimestamp() < time() ? 'expired' : 'active' ) );
		$min_qty = (int) get_post_meta( $id, '_sv_coupon_min_qty', true );
		$min_amount = (float) $coupon->get_minimum_amount();
		return array(
			'id'                    => $id,
			'code'                  => $coupon->get_code(),
			'title'                 => $title !== '' ? $title : $coupon->get_code(),
			'method'                => $method,
			'type'                  => $type,
			'amount'                => (float) $coupon->get_amount(),
			'scope'                 => $scope,
			'items'                 => $items,
			'usage_count'           => (int) $coupon->get_usage_count(),
			'usage_limit'           => (int) $coupon->get_usage_limit(),
			'usage_limit_per_user'  => (int) $coupon->get_usage_limit_per_user(),
			'min_mode'              => $min_qty > 0 ? 'qty' : ( $min_amount > 0 ? 'amount' : 'none' ),
			'min_amount'            => $min_amount,
			'min_qty'               => $min_qty,
			'starts'                => (string) get_post_meta( $id, '_sv_coupon_starts', true ),
			'expires'               => $expires ? $expires->getTimestamp() : 0,
			'status'                => $status,
			'post_status'           => $post_status,
			'created'               => get_post_field( 'post_date', $id ),
			'modified'              => get_post_field( 'post_modified', $id ),
			'author'                => (int) get_post_field( 'post_author', $id ),
		);
	}

	public static function coupon_discount_label( $data ) {
		if ( $data['type'] === 'percent' ) {
			$amount = rtrim( rtrim( sprintf( '%.2F', $data['amount'] ), '0' ), '.' );
			return sprintf( __( '%s%% off', 'skillzversity-lms' ), $amount );
		}
		return sprintf( __( '%s off', 'skillzversity-lms' ), SV_Replica_Core::money( $data['amount'] ) );
	}

	private static function coupon_item_label( $item ) {
		$parts = explode( ':', (string) $item, 2 );
		if ( count( $parts ) !== 2 ) {
			return (string) $item;
		}
		list( $type, $id ) = array( $parts[0], (int) $parts[1] );
		if ( $type === 'category' ) {
			$term = get_term( $id, 'sv_course_category' );
			return $term && ! is_wp_error( $term ) ? sprintf( __( 'Category: %s', 'skillzversity-lms' ), $term->name ) : sprintf( __( 'Category #%d', 'skillzversity-lms' ), $id );
		}
		$title = get_the_title( $id );
		return $title ? $title : sprintf( __( '#%d', 'skillzversity-lms' ), $id );
	}

	private static function coupon_applies_text( $data ) {
		$scopes = self::coupon_scopes();
		$label = $scopes[ $data['scope'] ] ?? $data['scope'];
		if ( in_array( $data['scope'], array( 'specific', 'specific_plans' ), true ) && $data['items'] ) {
			$names = array_map( array( __CLASS__, 'coupon_item_label' ), $data['items'] );
			$shown = implode( ', ', array_slice( $names, 0, 2 ) );
			if ( count( $names ) > 2 ) {
				$shown .= sprintf( __( ' +%d more', 'skillzversity-lms' ), count( $names ) - 2 );
			}
			return $shown;
		}
		return $label;
	}

	/** @return int[] product IDs for a scope + items (never empty: [0] blocks Woo's unrestricted fallback). */
	public static function coupon_product_ids( $scope, $items ) {
		$course_products = static function () {
			return class_exists( 'SV_P2A_Core' ) ? SV_P2A_Core::course_product_ids() : array();
		};
		$bundle_products = static function () {
			$ids = array();
			foreach ( get_posts( array( 'post_type' => 'sv_bundle', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $bid ) {
				$pid = (int) get_post_meta( $bid, '_sv_bundle_product_id', true );
				if ( $pid ) {
					$ids[] = $pid;
				}
			}
			return $ids;
		};
		$plan_products = static function () {
			$ids = array();
			foreach ( get_posts( array( 'post_type' => 'sv_plan', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $pid ) {
				$prod = (int) get_post_meta( $pid, '_sv_plan_product_id', true );
				if ( $prod ) {
					$ids[] = $prod;
				}
			}
			return $ids;
		};
		switch ( $scope ) {
			case 'all_courses':
				$ids = $course_products();
				break;
			case 'all_bundles':
				$ids = $bundle_products();
				break;
			case 'all_courses_bundles':
				$ids = array_merge( $course_products(), $bundle_products() );
				break;
			case 'all_plans':
				$ids = $plan_products();
				break;
			case 'specific_plans':
				$ids = array();
				foreach ( (array) $items as $item ) {
					$parts = explode( ':', (string) $item, 2 );
					if ( count( $parts ) === 2 && $parts[0] === 'plan' ) {
						$prod = (int) get_post_meta( (int) $parts[1], '_sv_plan_product_id', true );
						if ( $prod ) {
							$ids[] = $prod;
						}
					}
				}
				break;
			case 'specific':
			default:
				$ids = array();
				foreach ( (array) $items as $item ) {
					$parts = explode( ':', (string) $item, 2 );
					if ( count( $parts ) !== 2 ) {
						continue;
					}
					$id = (int) $parts[1];
					if ( $parts[0] === 'course' ) {
						$pid = SV_Enrollment::product_id( $id );
						if ( $pid ) {
							$ids[] = $pid;
						}
					} elseif ( $parts[0] === 'bundle' ) {
						$pid = (int) get_post_meta( $id, '_sv_bundle_product_id', true );
						if ( $pid ) {
							$ids[] = $pid;
						}
					} elseif ( $parts[0] === 'category' ) {
						$course_ids = get_posts( array(
							'post_type'      => 'sv_course',
							'post_status'    => 'any',
							'posts_per_page' => -1,
							'fields'         => 'ids',
							'tax_query'      => array( array( 'taxonomy' => 'sv_course_category', 'field' => 'term_id', 'terms' => array( $id ) ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						) );
						foreach ( (array) $course_ids as $cid ) {
							$pid = SV_Enrollment::product_id( (int) $cid );
							if ( $pid ) {
								$ids[] = $pid;
							}
						}
					}
				}
				break;
		}
		$ids = array_values( array_unique( array_map( 'absint', (array) $ids ) ) );
		return $ids ? $ids : array( 0 );
	}

	/** All LMS coupons (ours by meta, or restricted to LMS products). @return array[] coupon_data rows */
	private static function all_coupon_data() {
		$posts = get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => array( 'publish', 'draft', 'trash' ), 'posts_per_page' => 200, 'orderby' => 'date', 'order' => 'DESC' ) );
		$lms_products = class_exists( 'SV_P2A_Core' ) ? SV_P2A_Core::lms_product_ids() : array();
		$rows = array();
		foreach ( (array) $posts as $post ) {
			$coupon = new WC_Coupon( $post->ID );
			$product_ids = array_map( 'intval', (array) $coupon->get_product_ids() );
			if ( get_post_meta( $post->ID, '_sv_lms_coupon', true ) || array_intersect( $product_ids, $lms_products ) ) {
				$rows[] = self::coupon_data( $coupon );
			}
		}
		return $rows;
	}

	// =====================================================================
	// Coupons — list page
	// =====================================================================

	public static function page_coupons() {
		self::guard();
		if ( ! class_exists( 'WC_Coupon' ) ) {
			self::woo_missing( __( 'Coupons', 'skillzversity-lms' ) );
			return;
		}
		if ( isset( $_GET['coupon_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = sanitize_text_field( wp_unslash( $_GET['coupon_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::coupon_editor( $raw === 'new' ? 0 : absint( $raw ) );
			return;
		}

		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$applies = isset( $_GET['applies_to'] ) ? sanitize_key( wp_unslash( $_GET['applies_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'title'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = isset( $_GET['order'] ) && sanitize_key( wp_unslash( $_GET['order'] ) ) === 'desc' ? 'desc' : 'asc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, array( 'all', 'active', 'inactive', 'trash', 'expired' ), true ) ) {
			$status = 'all';
		}
		if ( $applies !== '' && ! isset( self::coupon_scopes()[ $applies ] ) ) {
			$applies = '';
		}

		$all = self::all_coupon_data();
		$counts = array( 'all' => 0, 'active' => 0, 'inactive' => 0, 'trash' => 0, 'expired' => 0 );
		foreach ( $all as $row ) {
			if ( $row['status'] !== 'trash' ) {
				$counts['all']++;
			}
			$counts[ $row['status'] ]++;
		}
		$filtered = array();
		foreach ( $all as $row ) {
			if ( $status === 'all' && $row['status'] === 'trash' ) {
				continue;
			}
			if ( $status !== 'all' && $row['status'] !== $status ) {
				continue;
			}
			if ( $applies !== '' && $row['scope'] !== $applies ) {
				continue;
			}
			if ( $search !== '' && stripos( $row['title'], $search ) === false && stripos( $row['code'], $search ) === false ) {
				continue;
			}
			$filtered[] = $row;
		}
		usort( $filtered, static function ( $a, $b ) use ( $orderby, $order ) {
			$cmp = 0;
			if ( $orderby === 'code' ) {
				$cmp = strcasecmp( $a['code'], $b['code'] );
			} elseif ( $orderby === 'usage' ) {
				$cmp = $a['usage_count'] <=> $b['usage_count'];
			} elseif ( $orderby === 'validity' ) {
				$cmp = ( $a['expires'] ?: PHP_INT_MAX ) <=> ( $b['expires'] ?: PHP_INT_MAX );
			} else {
				$cmp = strcasecmp( $a['title'], $b['title'] );
			}
			return $order === 'desc' ? -$cmp : $cmp;
		} );
		$total = count( $filtered );
		$rows = array_slice( $filtered, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$has_filters = $status !== 'all' || $applies !== '';

		$actions = '<a class="sv-rp__btn sv-rp__btn--primary" href="' . esc_url( add_query_arg( array( 'page' => 'sv-coupons', 'coupon_id' => 'new' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Create Coupon', 'skillzversity-lms' ) . '</a>';
		SV_Replica_Core::page_open( __( 'Coupons', 'skillzversity-lms' ), $actions );
		self::notice();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-coupons">';
		wp_nonce_field( 'sv_replica_bulk' );

		ob_start();
		SV_Replica_Core::counted_select( 'status', $status, array(
			'all'      => array( __( 'All', 'skillzversity-lms' ), $counts['all'] ),
			'active'   => array( __( 'Active', 'skillzversity-lms' ), $counts['active'] ),
			'inactive' => array( __( 'Inactive', 'skillzversity-lms' ), $counts['inactive'] ),
			'trash'    => array( __( 'Trash', 'skillzversity-lms' ), $counts['trash'] ),
			'expired'  => array( __( 'Expired', 'skillzversity-lms' ), $counts['expired'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		$scope_options = array( '' => array( __( 'All', 'skillzversity-lms' ), null ) );
		foreach ( self::coupon_scopes() as $key => $label ) {
			$scope_options[ $key ] = array( $label, null );
		}
		SV_Replica_Core::counted_select( 'applies_to', $applies, $scope_options, __( 'Applies To', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		SV_Replica_Core::toolbar( array(
			'bulk'               => array(
				'active'   => __( 'Active', 'skillzversity-lms' ),
				'inactive' => __( 'Inactive', 'skillzversity-lms' ),
				'trash'    => __( 'Trash', 'skillzversity-lms' ),
			),
			'search'             => $search,
			'search_placeholder' => __( 'Search title or code…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $has_filters,
		) );

		SV_Replica_Core::table_open( array(
			'title'    => array( __( 'Title', 'skillzversity-lms' ), true ),
			'code'     => array( __( 'Code', 'skillzversity-lms' ), true ),
			'type'     => array( __( 'Type', 'skillzversity-lms' ), false ),
			'discount' => array( __( 'Discount', 'skillzversity-lms' ), false ),
			'applies'  => array( __( 'Applies to', 'skillzversity-lms' ), false ),
			'usage'    => array( __( 'Usage', 'skillzversity-lms' ), true ),
			'validity' => array( __( 'Validity', 'skillzversity-lms' ), true ),
			'status'   => array( __( 'Status', 'skillzversity-lms' ), false ),
			'action'   => array( __( 'Action', 'skillzversity-lms' ), false ),
		), $orderby, $order );

		if ( ! $rows ) {
			echo '<tr><td colspan="10">';
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Coupons Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
			echo '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$edit_url = add_query_arg( array( 'page' => 'sv-coupons', 'coupon_id' => $row['id'] ), admin_url( 'admin.php' ) );
			$validity = $row['expires'] ? SV_Replica_Core::date_fmt( $row['expires'] ) : __( 'No expiry', 'skillzversity-lms' );
			if ( $row['starts'] && strtotime( $row['starts'] ) > strtotime( current_time( 'mysql' ) ) ) {
				$validity = sprintf( __( 'Starts %s', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( $row['starts'] ) );
			}
			echo '<tr>';
			echo '<td><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $row['id'] ) . '"></td>';
			echo '<td><a href="' . esc_url( $edit_url ) . '"><strong>' . esc_html( $row['title'] ) . '</strong></a></td>';
			echo '<td><code>' . esc_html( $row['code'] ) . '</code>' . ( $row['method'] === 'automatic' ? ' ' . SV_Replica_Core::badge( __( 'Automatic', 'skillzversity-lms' ), 'blue' ) : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( $row['type'] === 'percent' ? __( 'Percent', 'skillzversity-lms' ) : __( 'Amount', 'skillzversity-lms' ) ) . '</td>';
			echo '<td>' . esc_html( self::coupon_discount_label( $row ) ) . '</td>';
			echo '<td>' . esc_html( self::coupon_applies_text( $row ) ) . '</td>';
			echo '<td>' . esc_html( $row['usage_count'] . ' / ' . ( $row['usage_limit'] ? $row['usage_limit'] : '∞' ) ) . '</td>';
			echo '<td>' . esc_html( $validity ) . '</td>';
			echo '<td>' . SV_Replica_Core::status_badge( $row['status'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><a class="sv-rp__link" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'skillzversity-lms' ) . '</a></td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	// =====================================================================
	// Coupons — editor
	// =====================================================================

	private static function coupon_editor( $coupon_id ) {
		$is_new = ! $coupon_id;
		$data = null;
		if ( ! $is_new ) {
			if ( get_post_type( $coupon_id ) !== 'shop_coupon' ) {
				SV_Replica_Core::page_open( __( 'Coupons', 'skillzversity-lms' ) );
				SV_Replica_Core::empty_state( __( 'Coupon not found.', 'skillzversity-lms' ) );
				SV_Replica_Core::page_close();
				return;
			}
			$data = self::coupon_data( new WC_Coupon( $coupon_id ) );
		} else {
			$data = array(
				'id' => 0, 'code' => '', 'title' => '', 'method' => 'code', 'type' => 'percent', 'amount' => '',
				'scope' => 'all_courses_bundles', 'items' => array(), 'usage_count' => 0, 'usage_limit' => 0,
				'usage_limit_per_user' => 0, 'min_mode' => 'none', 'min_amount' => '', 'min_qty' => 0,
				'starts' => '', 'expires' => 0, 'status' => 'active', 'created' => '', 'modified' => '', 'author' => 0,
			);
		}
		$starts_local = $data['starts'] ? date( 'Y-m-d\TH:i', strtotime( $data['starts'] ) ) : ''; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$ends_local = $data['expires'] ? wp_date( 'Y-m-d\TH:i', $data['expires'] ) : '';
		$has_end = $data['expires'] > 0;
		$author = $data['author'] ? get_userdata( $data['author'] ) : null;

		$actions = '<a class="sv-rp__btn sv-rp__btn--outline" href="' . esc_url( admin_url( 'admin.php?page=sv-coupons' ) ) . '">' . esc_html__( 'Cancel', 'skillzversity-lms' ) . '</a> ';
		$actions .= '<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-coupon-save">' . esc_html( $is_new ? __( 'Create Coupon', 'skillzversity-lms' ) : __( 'Save Coupon', 'skillzversity-lms' ) ) . '</button>';
		SV_Replica_Core::page_open( $is_new ? __( 'Create Coupon', 'skillzversity-lms' ) : __( 'Update Coupon', 'skillzversity-lms' ), $actions );
		self::notice();
		if ( ! $is_new ) {
			echo '<p class="sv-rp__meta-line">' . SV_Replica_Core::status_badge( $data['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( $data['modified'] ) {
				echo ' <span class="sv-rp__muted">' . esc_html( sprintf( __( 'Updated by %1$s at %2$s', 'skillzversity-lms' ), $author ? $author->display_name : __( 'System', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( $data['modified'] ) ) ) . '</span>';
			}
			echo '</p>';
		}
		echo '<input type="hidden" id="svr-coupon-id" value="' . esc_attr( $data['id'] ) . '">';
		echo '<div class="sv-rp__grid"><div>';

		// Coupon Info.
		SV_Replica_Core::card_open( __( 'Coupon Info', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__field"><label>' . esc_html__( 'Method', 'skillzversity-lms' ) . '</label><div class="sv-rp__radios">';
		foreach ( array( 'code' => __( 'Code', 'skillzversity-lms' ), 'automatic' => __( 'Automatic', 'skillzversity-lms' ) ) as $value => $label ) {
			echo '<label class="sv-rp__radio"><input type="radio" name="svr-coupon-method" value="' . esc_attr( $value ) . '"' . checked( $data['method'], $value, false ) . ( $is_new ? '' : ' disabled' ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</div>' . ( $is_new ? '' : '<span class="sv-rp__hint">' . esc_html__( 'Method cannot be changed after creation.', 'skillzversity-lms' ) . '</span>' ) . '</div>';
		echo '<div class="sv-rp__field"><label for="svr-coupon-title">' . esc_html__( 'Title', 'skillzversity-lms' ) . '</label><input type="text" id="svr-coupon-title" value="' . esc_attr( $data['title'] ) . '" placeholder="' . esc_attr__( 'e.g. Back to School Offer', 'skillzversity-lms' ) . '"></div>';
		echo '<div class="sv-rp__field" id="svr-coupon-code-wrap"' . ( $data['method'] === 'automatic' ? ' hidden' : '' ) . '><label for="svr-coupon-code">' . esc_html__( 'Code', 'skillzversity-lms' ) . '</label><div class="svr-inline"><input type="text" id="svr-coupon-code" value="' . esc_attr( $data['code'] ) . '" placeholder="' . esc_attr__( 'Coupon code', 'skillzversity-lms' ) . '"><button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-coupon-generate">' . esc_html__( 'Generate', 'skillzversity-lms' ) . '</button></div></div>';
		echo '<div class="sv-rp__field"><label>' . esc_html__( 'Status', 'skillzversity-lms' ) . '</label>' . SV_Replica_Core::toggle( 'svr-coupon-active', $data['status'] !== 'inactive', array( 'id' => 'svr-coupon-active' ) ) . '<span class="sv-rp__hint">' . esc_html__( 'Active coupons can be used at checkout.', 'skillzversity-lms' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		SV_Replica_Core::card_close();

		// Discount.
		SV_Replica_Core::card_open( __( 'Discount', 'skillzversity-lms' ) );
		echo '<div class="svr-two-col">';
		echo '<div class="sv-rp__field"><label>' . esc_html__( 'Type', 'skillzversity-lms' ) . '</label><div class="sv-rp__radios">';
		foreach ( array( 'percent' => __( 'Percent', 'skillzversity-lms' ), 'amount' => __( 'Amount', 'skillzversity-lms' ) ) as $value => $label ) {
			echo '<label class="sv-rp__radio"><input type="radio" name="svr-coupon-type" value="' . esc_attr( $value ) . '"' . checked( $data['type'], $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</div></div>';
		echo '<div class="sv-rp__field"><label for="svr-coupon-amount">' . esc_html__( 'Value', 'skillzversity-lms' ) . '</label><input type="number" id="svr-coupon-amount" min="0" step="0.01" value="' . esc_attr( $data['amount'] ) . '"><span class="sv-rp__hint" id="svr-coupon-amount-hint">' . esc_html( $data['type'] === 'percent' ? __( 'Percentage off (1–100).', 'skillzversity-lms' ) : __( 'Fixed amount off each eligible item.', 'skillzversity-lms' ) ) . '</span></div>';
		echo '</div>';
		echo '<div class="sv-rp__field"><label for="svr-coupon-scope">' . esc_html__( 'Applies to', 'skillzversity-lms' ) . '</label><select id="svr-coupon-scope">';
		foreach ( self::coupon_scopes() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $data['scope'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></div>';
		$needs_items = in_array( $data['scope'], array( 'specific', 'specific_plans' ), true );
		echo '<div class="sv-rp__field" id="svr-coupon-items-wrap"' . ( $needs_items ? '' : ' hidden' ) . '><label>' . esc_html__( 'Selected items', 'skillzversity-lms' ) . '</label>';
		echo '<div id="svr-coupon-items" class="svr-chips">';
		foreach ( $data['items'] as $item ) {
			echo '<span class="svr-chip" data-item="' . esc_attr( $item ) . '">' . esc_html( self::coupon_item_label( $item ) ) . '<button type="button" class="svr-chip-remove" aria-label="' . esc_attr__( 'Remove', 'skillzversity-lms' ) . '">&times;</button></span>';
		}
		echo '</div><p><button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-open-modal="svr-coupon-items-modal">' . esc_html__( 'Add Items', 'skillzversity-lms' ) . '</button></p></div>';
		SV_Replica_Core::card_close();

		// Usage Limitation.
		SV_Replica_Core::card_open( __( 'Usage Limitation', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__field"><label class="sv-rp__check"><input type="checkbox" id="svr-coupon-limit-total-on"' . checked( $data['usage_limit'] > 0, true, false ) . '> ' . esc_html__( 'Limit total usage', 'skillzversity-lms' ) . '</label>';
		echo '<input type="number" id="svr-coupon-limit-total" min="1" step="1" value="' . esc_attr( $data['usage_limit'] ? $data['usage_limit'] : '' ) . '" placeholder="' . esc_attr__( 'e.g. 100', 'skillzversity-lms' ) . '"></div>';
		echo '<div class="sv-rp__field"><label class="sv-rp__check"><input type="checkbox" id="svr-coupon-limit-user-on"' . checked( $data['usage_limit_per_user'] > 0, true, false ) . '> ' . esc_html__( 'Limit usage per user', 'skillzversity-lms' ) . '</label>';
		echo '<input type="number" id="svr-coupon-limit-user" min="1" step="1" value="' . esc_attr( $data['usage_limit_per_user'] ? $data['usage_limit_per_user'] : '' ) . '" placeholder="' . esc_attr__( 'e.g. 1', 'skillzversity-lms' ) . '"></div>';
		SV_Replica_Core::card_close();

		// Minimum Purchase Requirements.
		SV_Replica_Core::card_open( __( 'Minimum Purchase Requirements', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__field"><div class="sv-rp__radios">';
		foreach ( array( 'none' => __( 'No minimum requirement', 'skillzversity-lms' ), 'amount' => __( 'Minimum purchase amount', 'skillzversity-lms' ), 'qty' => __( 'Minimum quantity of items', 'skillzversity-lms' ) ) as $value => $label ) {
			echo '<label class="sv-rp__radio"><input type="radio" name="svr-coupon-min-mode" value="' . esc_attr( $value ) . '"' . checked( $data['min_mode'], $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</div></div>';
		echo '<div class="sv-rp__field" id="svr-coupon-min-amount-wrap"' . ( $data['min_mode'] === 'amount' ? '' : ' hidden' ) . '><label for="svr-coupon-min-amount">' . esc_html__( 'Minimum amount', 'skillzversity-lms' ) . '</label><input type="number" id="svr-coupon-min-amount" min="0" step="0.01" value="' . esc_attr( $data['min_amount'] ) . '"></div>';
		echo '<div class="sv-rp__field" id="svr-coupon-min-qty-wrap"' . ( $data['min_mode'] === 'qty' ? '' : ' hidden' ) . '><label for="svr-coupon-min-qty">' . esc_html__( 'Minimum quantity', 'skillzversity-lms' ) . '</label><input type="number" id="svr-coupon-min-qty" min="1" step="1" value="' . esc_attr( $data['min_qty'] ? $data['min_qty'] : '' ) . '"></div>';
		SV_Replica_Core::card_close();

		// Validity.
		SV_Replica_Core::card_open( __( 'Validity', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__field"><label for="svr-coupon-starts">' . esc_html__( 'Starts', 'skillzversity-lms' ) . '</label><input type="datetime-local" id="svr-coupon-starts" value="' . esc_attr( $starts_local ) . '"><span class="sv-rp__hint">' . esc_html__( 'Leave empty to start immediately.', 'skillzversity-lms' ) . '</span></div>';
		echo '<div class="sv-rp__field"><label>' . esc_html__( 'Set end date', 'skillzversity-lms' ) . '</label>' . SV_Replica_Core::toggle( 'svr-coupon-has-end', $has_end, array( 'id' => 'svr-coupon-has-end' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="sv-rp__field" id="svr-coupon-ends-wrap"' . ( $has_end ? '' : ' hidden' ) . '><label for="svr-coupon-ends">' . esc_html__( 'Ends', 'skillzversity-lms' ) . '</label><input type="datetime-local" id="svr-coupon-ends" value="' . esc_attr( $ends_local ) . '"></div>';
		SV_Replica_Core::card_close();

		echo '</div><div>';

		// Live preview ticket.
		echo '<h3 class="sv-rp__section-title">' . esc_html__( 'Preview', 'skillzversity-lms' ) . '</h3>';
		echo '<div class="sv-rp__ticket" id="svr-coupon-preview">';
		echo '<p class="svr-ticket-title" id="svr-preview-title">' . esc_html( $data['title'] ? $data['title'] : __( 'Coupon title', 'skillzversity-lms' ) ) . '</p>';
		echo '<p class="sv-rp__ticket-discount" id="svr-preview-discount">' . esc_html( $is_new ? '0% OFF' : strtoupper( self::coupon_discount_label( $data ) ) ) . '</p>';
		echo '<p><span class="sv-rp__ticket-code" id="svr-preview-code">' . esc_html( $data['method'] === 'automatic' ? __( 'Automatic', 'skillzversity-lms' ) : ( $data['code'] ? $data['code'] : 'CODE' ) ) . '</span></p>';
		echo '<p class="sv-rp__muted" id="svr-preview-validity">' . esc_html( $data['expires'] ? sprintf( __( 'Valid until %s', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( $data['expires'] ) ) : __( 'No expiry', 'skillzversity-lms' ) ) . '</p>';
		echo '</div>';

		// Type / Details / Activity.
		SV_Replica_Core::card_open( __( 'Details', 'skillzversity-lms' ) );
		echo '<dl>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Method', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $data['method'] === 'automatic' ? __( 'Automatic', 'skillzversity-lms' ) : __( 'Code', 'skillzversity-lms' ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Type', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $data['type'] === 'percent' ? __( 'Percent', 'skillzversity-lms' ) : __( 'Amount', 'skillzversity-lms' ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Applies to', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( self::coupon_applies_text( $data ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Usage', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $data['usage_count'] . ' / ' . ( $data['usage_limit'] ? $data['usage_limit'] : '∞' ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Created', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $data['created'] ? SV_Replica_Core::date_fmt( $data['created'] ) : '—' ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Updated', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $data['modified'] ? SV_Replica_Core::date_fmt( $data['modified'] ) : '—' ) . '</dd></div>';
		echo '</dl>';
		SV_Replica_Core::card_close();

		echo '</div></div>';

		// Add Items modal.
		?>
		<div class="sv-rp__modal-backdrop" id="svr-coupon-items-modal" hidden>
			<div class="sv-rp__modal sv-rp__modal--lg" role="dialog" aria-modal="true" aria-labelledby="svr-coupon-items-title">
				<h3 id="svr-coupon-items-title"><?php esc_html_e( 'Add Items', 'skillzversity-lms' ); ?></h3>
				<div class="sv-rp__field">
					<input type="search" id="svr-coupon-items-search" placeholder="<?php esc_attr_e( 'Search…', 'skillzversity-lms' ); ?>" autocomplete="off">
				</div>
				<div id="svr-coupon-items-results" class="svr-items-results"></div>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-coupon-items-add"><?php esc_html_e( 'Add Selected', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		SV_Replica_Core::page_close();
	}

	// =====================================================================
	// Coupons — AJAX
	// =====================================================================

	public static function ajax_coupon_items_search() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'specific'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$items = array();
		if ( $scope === 'specific_plans' ) {
			$plans = get_posts( array( 'post_type' => 'sv_plan', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 20, 'orderby' => 'title', 'order' => 'ASC', 's' => $q ) );
			foreach ( (array) $plans as $plan ) {
				$items[] = array( 'value' => 'plan:' . $plan->ID, 'label' => $plan->post_title, 'sub' => sprintf( __( 'Membership plan · %d days', 'skillzversity-lms' ), SV_P2_Subscriptions::plan_duration( $plan->ID ) ) );
			}
		} else {
			$courses = get_posts( array( 'post_type' => 'sv_course', 'post_status' => array( 'publish', 'draft', 'pending', 'private' ), 'posts_per_page' => 20, 'orderby' => 'title', 'order' => 'ASC', 's' => $q ) );
			foreach ( (array) $courses as $course ) {
				$items[] = array( 'value' => 'course:' . $course->ID, 'label' => $course->post_title, 'sub' => __( 'Course', 'skillzversity-lms' ) );
			}
			$bundles = get_posts( array( 'post_type' => 'sv_bundle', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 20, 'orderby' => 'title', 'order' => 'ASC', 's' => $q ) );
			foreach ( (array) $bundles as $bundle ) {
				$items[] = array( 'value' => 'bundle:' . $bundle->ID, 'label' => $bundle->post_title, 'sub' => __( 'Bundle', 'skillzversity-lms' ) );
			}
			$terms = get_terms( array( 'taxonomy' => 'sv_course_category', 'hide_empty' => false, 'search' => $q, 'number' => 20 ) );
			foreach ( (array) $terms as $term ) {
				if ( is_wp_error( $term ) ) {
					continue;
				}
				$items[] = array( 'value' => 'category:' . $term->term_id, 'label' => $term->name, 'sub' => __( 'Category', 'skillzversity-lms' ) );
			}
		}
		SV_Replica_Core::json_ok( array( 'items' => $items ) );
	}

	public static function ajax_coupon_save() {
		SV_Replica_Core::check_ajax( 'manage_options' );
		$coupon_id = isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$is_new = ! $coupon_id;
		if ( ! $is_new && get_post_type( $coupon_id ) !== 'shop_coupon' ) {
			SV_Replica_Core::json_err( __( 'Coupon not found.', 'skillzversity-lms' ), 404 );
		}
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$method = $is_new
			? ( isset( $_POST['method'] ) && sanitize_key( wp_unslash( $_POST['method'] ) ) === 'automatic' ? 'automatic' : 'code' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: ( (string) get_post_meta( $coupon_id, '_sv_coupon_method', true ) === 'automatic' ? 'automatic' : 'code' );
		$type = isset( $_POST['type'] ) && sanitize_key( wp_unslash( $_POST['type'] ) ) === 'amount' ? 'amount' : 'percent'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$amount = isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( $amount <= 0 ) {
			SV_Replica_Core::json_err( __( 'Enter a discount value greater than zero.', 'skillzversity-lms' ) );
		}
		if ( $type === 'percent' && $amount > 100 ) {
			SV_Replica_Core::json_err( __( 'Percentage discount cannot exceed 100%.', 'skillzversity-lms' ) );
		}
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'all_courses_bundles'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! isset( self::coupon_scopes()[ $scope ] ) ) {
			$scope = 'all_courses_bundles';
		}
		$items = array();
		if ( isset( $_POST['items'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			foreach ( (array) wp_unslash( $_POST['items'] ) as $raw ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$raw = sanitize_text_field( $raw );
				if ( preg_match( '/^(course|bundle|category|plan):\d+$/', $raw ) ) {
					$items[] = $raw;
				}
			}
		}
		$items = array_values( array_unique( $items ) );
		if ( in_array( $scope, array( 'specific', 'specific_plans' ), true ) && ! $items ) {
			SV_Replica_Core::json_err( __( 'Select at least one item for this scope.', 'skillzversity-lms' ) );
		}

		// Code.
		if ( $method === 'automatic' ) {
			$code = $is_new ? 'AUTO-' . strtoupper( wp_generate_password( 10, false ) ) : ( new WC_Coupon( $coupon_id ) )->get_code();
		} else {
			$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( $code === '' ) {
				$code = 'SV-' . strtoupper( wp_generate_password( 8, false ) );
			}
		}
		$existing_id = function_exists( 'wc_get_coupon_id_by_code' ) ? wc_get_coupon_id_by_code( $code ) : 0;
		if ( $existing_id && (int) $existing_id !== $coupon_id ) {
			SV_Replica_Core::json_err( __( 'That coupon code already exists.', 'skillzversity-lms' ) );
		}
		if ( $title === '' ) {
			$title = $code;
		}

		$usage_limit = ! empty( $_POST['usage_limit_on'] ) ? absint( $_POST['usage_limit'] ?? 0 ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$usage_limit_user = ! empty( $_POST['usage_limit_user_on'] ) ? absint( $_POST['usage_limit_user'] ?? 0 ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$min_mode = isset( $_POST['min_mode'] ) ? sanitize_key( wp_unslash( $_POST['min_mode'] ) ) : 'none'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$min_amount = $min_mode === 'amount' ? max( 0, (float) ( $_POST['min_amount'] ?? 0 ) ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$min_qty = $min_mode === 'qty' ? max( 0, absint( $_POST['min_qty'] ?? 0 ) ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$starts = '';
		if ( ! empty( $_POST['starts'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$ts = strtotime( sanitize_text_field( wp_unslash( $_POST['starts'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$starts = $ts ? date( 'Y-m-d H:i:s', $ts ) : ''; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		}
		$expires = null;
		if ( ! empty( $_POST['has_end'] ) && ! empty( $_POST['ends'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$ts = strtotime( sanitize_text_field( wp_unslash( $_POST['ends'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$expires = $ts ? $ts : null;
		}
		if ( $starts && $expires && strtotime( $starts ) > $expires ) {
			SV_Replica_Core::json_err( __( 'End date must be after the start date.', 'skillzversity-lms' ) );
		}
		$active = ! empty( $_POST['active'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$coupon = $is_new ? new WC_Coupon() : new WC_Coupon( $coupon_id );
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type === 'percent' ? 'percent' : 'fixed_product' );
		$coupon->set_amount( $amount );
		$coupon->set_product_ids( self::coupon_product_ids( $scope, $items ) );
		$coupon->set_product_categories( array() );
		$coupon->set_usage_limit( $usage_limit );
		$coupon->set_usage_limit_per_user( $usage_limit_user );
		$coupon->set_minimum_amount( $min_amount );
		$coupon->set_date_expires( $expires );
		$coupon->set_status( $active ? 'publish' : 'draft' );
		$saved_id = $coupon->save();
		if ( ! $saved_id ) {
			SV_Replica_Core::json_err( __( 'Coupon could not be saved (the code may already exist).', 'skillzversity-lms' ) );
		}
		update_post_meta( $saved_id, '_sv_lms_coupon', 1 );
		update_post_meta( $saved_id, '_sv_coupon_title', $title );
		update_post_meta( $saved_id, '_sv_coupon_method', $method );
		update_post_meta( $saved_id, '_sv_coupon_scope', $scope );
		update_post_meta( $saved_id, '_sv_coupon_items', $items );
		update_post_meta( $saved_id, '_sv_coupon_starts', $starts );
		update_post_meta( $saved_id, '_sv_coupon_min_qty', $min_qty );
		// Phase 2 compatibility: course item IDs (empty = all paid courses there).
		$course_ids = array();
		foreach ( $items as $item ) {
			$parts = explode( ':', $item, 2 );
			if ( count( $parts ) === 2 && $parts[0] === 'course' ) {
				$course_ids[] = (int) $parts[1];
			}
		}
		update_post_meta( $saved_id, '_sv_course_ids', $course_ids );

		SV_Replica_Core::json_ok( array(
			'id'       => (int) $saved_id,
			'code'     => $code,
			'redirect' => add_query_arg( array( 'page' => 'sv-coupons', 'svr_msg' => sprintf( __( 'Coupon %s saved.', 'skillzversity-lms' ), $title ) ), admin_url( 'admin.php' ) ),
		), sprintf( __( 'Coupon %s saved.', 'skillzversity-lms' ), $title ) );
	}

	// =====================================================================
	// Coupons — validity + automatic engine
	// =====================================================================

	/** Eligible quantity in cart for a coupon (products in its restriction list). */
	private static function coupon_cart_qty( $coupon ) {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return 0;
		}
		$product_ids = array_map( 'intval', (array) $coupon->get_product_ids() );
		$qty = 0;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$pid = (int) $cart_item['product_id'];
			$vid = (int) ( $cart_item['variation_id'] ?? 0 );
			if ( ! $product_ids || in_array( $pid, $product_ids, true ) || ( $vid && in_array( $vid, $product_ids, true ) ) ) {
				$qty += (int) $cart_item['quantity'];
			}
		}
		return $qty;
	}

	/** Start-date + minimum-quantity enforcement for LMS coupons. */
	public static function coupon_is_valid( $valid, $coupon ) {
		if ( ! $valid || ! $coupon->get_id() || ! get_post_meta( $coupon->get_id(), '_sv_lms_coupon', true ) ) {
			return $valid;
		}
		$starts = (string) get_post_meta( $coupon->get_id(), '_sv_coupon_starts', true );
		if ( $starts && strtotime( $starts ) > strtotime( current_time( 'mysql' ) ) ) {
			return false;
		}
		$min_qty = (int) get_post_meta( $coupon->get_id(), '_sv_coupon_min_qty', true );
		if ( $min_qty > 0 && self::coupon_cart_qty( $coupon ) < $min_qty ) {
			return false;
		}
		return $valid;
	}

	public static function coupon_error_message( $message, $error_code, $coupon ) {
		if ( ! $coupon || ! $coupon->get_id() || ! get_post_meta( $coupon->get_id(), '_sv_lms_coupon', true ) ) {
			return $message;
		}
		$starts = (string) get_post_meta( $coupon->get_id(), '_sv_coupon_starts', true );
		if ( $starts && strtotime( $starts ) > strtotime( current_time( 'mysql' ) ) ) {
			return sprintf( __( 'This coupon becomes active on %s.', 'skillzversity-lms' ), SV_Replica_Core::date_fmt( $starts ) );
		}
		$min_qty = (int) get_post_meta( $coupon->get_id(), '_sv_coupon_min_qty', true );
		if ( $min_qty > 0 && self::coupon_cart_qty( $coupon ) < $min_qty ) {
			return sprintf( _n( 'This coupon requires at least %d eligible item in your cart.', 'This coupon requires at least %d eligible items in your cart.', $min_qty, 'skillzversity-lms' ), $min_qty );
		}
		return $message;
	}

	/** Is an automatic coupon currently eligible for the cart contents? */
	private static function automatic_coupon_eligible( $coupon ) {
		if ( ! $coupon->is_valid() ) {
			return false;
		}
		$product_ids = array_map( 'intval', (array) $coupon->get_product_ids() );
		$matched = false;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$pid = (int) $cart_item['product_id'];
			$vid = (int) ( $cart_item['variation_id'] ?? 0 );
			if ( ! $product_ids || in_array( $pid, $product_ids, true ) || ( $vid && in_array( $vid, $product_ids, true ) ) ) {
				$matched = true;
				break;
			}
		}
		if ( ! $matched ) {
			return false;
		}
		$min_amount = (float) $coupon->get_minimum_amount();
		if ( $min_amount > 0 && (float) WC()->cart->get_subtotal() < $min_amount ) {
			return false;
		}
		return true;
	}

	/** Auto-apply/remove automatic coupons as cart contents change. */
	public static function apply_automatic_coupons( $cart ) {
		static $running = false;
		if ( $running || is_admin() || ! $cart || $cart->is_empty() ) {
			return;
		}
		if ( ! SV_Replica_Core::settings_get( 'coupon_enable', 1 ) ) {
			return;
		}
		$running = true;
		$posts = get_posts( array(
			'post_type'      => 'shop_coupon',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array( 'key' => '_sv_coupon_method', 'value' => 'automatic' ),
				array( 'key' => '_sv_lms_coupon', 'value' => '1' ),
			),
		) );
		$applied = array_map( 'strtolower', (array) $cart->get_applied_coupons() );
		foreach ( (array) $posts as $post ) {
			$coupon = new WC_Coupon( $post->ID );
			$code = strtolower( $coupon->get_code() );
			$is_applied = in_array( $code, $applied, true );
			$eligible = self::automatic_coupon_eligible( $coupon );
			if ( $eligible && ! $is_applied ) {
				$cart->add_discount( $coupon->get_code() );
			} elseif ( ! $eligible && $is_applied ) {
				$cart->remove_coupon( $coupon->get_code() );
			}
		}
		$running = false;
	}
}
