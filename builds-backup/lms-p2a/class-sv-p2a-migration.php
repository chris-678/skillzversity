<?php
/**
 * Phase 2A history migration: Tutor LMS commerce history -> Skillzversity LMS.
 *
 * Imports Tutor orders, coupons, subscription plans/subscriptions and
 * course bundles from Tutor source tables into WooCommerce + the P2A
 * structures, preserving student, course, amount, status, date and
 * payment method.
 *
 * Source tables: reads `svsrc_tutor_*` temp tables when present (staging:
 * a read-only dump of the live Tutor tables imported under the svsrc_
 * prefix), otherwise the current site's own `{prefix}tutor_*` tables
 * (swap day: run on live after the LMS plugin is installed there).
 * Source user mapping uses `svsrc_users` (id,email) when present.
 * Nothing here ever writes to the source tables.
 *
 * Orders become real WooCommerce orders carrying meta
 * `_sv_tutor_order_id`, so the P2A Orders admin, Woo reports and refunds
 * all work on them. Idempotent: re-running skips already-imported rows.
 * Woo emails are suppressed during import.
 *
 * Loader: require this file, then call SV_P2A_Migration::register().
 * CLI: wp eval 'print_r( SV_P2A_Migration::run() );'
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2A_Migration {

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_post_sv_p2a_run_history_import', array( __CLASS__, 'handle_run' ) );
	}

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Tutor History Import', 'skillzversity-lms' ), __( 'Tutor History Import', 'skillzversity-lms' ), 'manage_options', 'sv-p2a-history', array( __CLASS__, 'page' ) );
	}

	// =====================================================================
	// Source discovery
	// =====================================================================

	/** Source table prefix: svsrc_ temp import wins, else current site prefix. */
	public static function source_prefix() {
		global $wpdb;
		$found = $wpdb->get_var( "SHOW TABLES LIKE 'svsrc_tutor_orders'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $found ) {
			return 'svsrc_';
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'tutor_orders' ) );
		return $found ? $wpdb->prefix : '';
	}

	private static function src( $name ) {
		$prefix = self::source_prefix();
		return $prefix ? $prefix . 'tutor_' . $name : '';
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/** @return array<string,int> source counts for preview/reporting. */
	public static function source_counts() {
		global $wpdb;
		$counts = array();
		foreach ( array( 'orders', 'order_items', 'coupons', 'coupon_usages', 'subscriptions', 'subscription_plans' ) as $name ) {
			$table = self::src( $name );
			$counts[ $name ] = $table && self::table_exists( $table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$prefix = self::source_prefix();
		$posts = $prefix . 'posts';
		$counts['bundles'] = $prefix && self::table_exists( $posts ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$posts} WHERE post_type = 'course-bundle' AND post_status = 'publish'" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $counts;
	}

	// =====================================================================
	// Mapping helpers
	// =====================================================================

	/** Tutor course/bundle ID -> sv_course ID via Phase 1's _sv_tutor_source_id meta. */
	public static function map_course( $tutor_id ) {
		global $wpdb;
		static $cache = array();
		$tutor_id = (int) $tutor_id;
		if ( isset( $cache[ $tutor_id ] ) ) {
			return $cache[ $tutor_id ];
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sv_tutor_source_id' WHERE p.post_type = 'sv_course' AND pm.meta_value = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$tutor_id
		) );
		$cache[ $tutor_id ] = $id;
		return $id;
	}

	/** Tutor bundle ID -> sv_bundle ID via _sv_tutor_source_id meta. */
	public static function map_bundle( $tutor_id ) {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sv_tutor_source_id' WHERE p.post_type = 'sv_bundle' AND pm.meta_value = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $tutor_id
		) );
		return $id;
	}

	/**
	 * Source user ID -> local user ID.
	 * 1) source account email (svsrc_users), 2) Tutor billing email
	 * (tutor_customers — covers deleted source accounts whose owner still
	 * has a local account under the same email), 3) same ID on swap day.
	 */
	public static function map_user( $source_user_id ) {
		global $wpdb;
		static $cache = array();
		$source_user_id = (int) $source_user_id;
		if ( isset( $cache[ $source_user_id ] ) ) {
			return $cache[ $source_user_id ];
		}
		$local = 0;
		$email = '';
		if ( self::table_exists( 'svsrc_users' ) ) {
			$email = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT user_email FROM svsrc_users WHERE ID = %d', $source_user_id ) );
		}
		if ( $email === '' ) {
			$customers = self::src( 'customers' );
			if ( $customers && self::table_exists( $customers ) ) {
				$email = (string) $wpdb->get_var( $wpdb->prepare( "SELECT billing_email FROM {$customers} WHERE user_id = %d", $source_user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		if ( $email !== '' ) {
			$user = get_user_by( 'email', $email );
			$local = $user ? (int) $user->ID : 0;
		} elseif ( get_userdata( $source_user_id ) ) {
			$local = $source_user_id;
		}
		$cache[ $source_user_id ] = $local;
		return $local;
	}

	/** Billing identity for a source user (for guest-order fallback). @return array{email:string,first:string,last:string} */
	public static function source_billing( $source_user_id ) {
		global $wpdb;
		$billing = array( 'email' => '', 'first' => '', 'last' => '' );
		$customers = self::src( 'customers' );
		if ( $customers && self::table_exists( $customers ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT billing_email, billing_first_name, billing_last_name FROM {$customers} WHERE user_id = %d", (int) $source_user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $row ) {
				$billing = array( 'email' => (string) $row->billing_email, 'first' => (string) $row->billing_first_name, 'last' => (string) $row->billing_last_name );
			}
		}
		if ( $billing['email'] === '' && self::table_exists( 'svsrc_users' ) ) {
			$billing['email'] = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT user_email FROM svsrc_users WHERE ID = %d', (int) $source_user_id ) );
		}
		return $billing;
	}

	/** @return int[] tutor order IDs already imported. */
	public static function imported_tutor_order_ids() {
		global $wpdb;
		$meta_table = $wpdb->prefix . 'wc_orders_meta';
		if ( self::table_exists( $meta_table ) ) {
			$ids = $wpdb->get_col( "SELECT meta_value FROM {$meta_table} WHERE meta_key = '_sv_tutor_order_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$ids = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_tutor_order_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return array_map( 'intval', (array) $ids );
	}

	// =====================================================================
	// Import steps
	// =====================================================================

	/** Tutor course-bundle posts -> sv_bundle (+ Woo product). */
	public static function import_bundles() {
		global $wpdb;
		$prefix = self::source_prefix();
		$result = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'details' => array() );
		if ( ! $prefix ) {
			return $result;
		}
		$posts_table = $prefix . 'posts';
		$meta_table = $prefix . 'postmeta';
		if ( ! self::table_exists( $posts_table ) || ! self::table_exists( $meta_table ) ) {
			return $result;
		}
		$bundles = $wpdb->get_results( "SELECT ID, post_title, post_content FROM {$posts_table} WHERE post_type = 'course-bundle' AND post_status = 'publish' ORDER BY ID ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $bundles as $bundle ) {
			$members_raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$meta_table} WHERE post_id = %d AND meta_key = 'bundle-course-ids'", (int) $bundle->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$member_ids = array();
			foreach ( array_filter( array_map( 'absint', explode( ',', (string) $members_raw ) ) ) as $tutor_course_id ) {
				$sv_id = self::map_course( $tutor_course_id );
				if ( $sv_id ) {
					$member_ids[] = $sv_id;
				}
			}
			if ( empty( $member_ids ) ) {
				$result['skipped']++;
				$result['details'][] = "bundle {$bundle->ID} ({$bundle->post_title}): no mappable member courses";
				continue;
			}
			$sale = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$meta_table} WHERE post_id = %d AND meta_key = 'tutor_course_sale_price'", (int) $bundle->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$regular = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$meta_table} WHERE post_id = %d AND meta_key = 'tutor_course_price'", (int) $bundle->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$price = $sale !== null && $sale !== '' ? (float) $sale : (float) $regular;
			$existing = self::map_bundle( (int) $bundle->ID );
			$saved = SV_P2_Commerce::save_bundle( array(
				'bundle_id'   => $existing,
				'name'        => $bundle->post_title,
				'price'       => $price,
				'description' => $bundle->post_content,
				'course_ids'  => $member_ids,
			) );
			if ( is_wp_error( $saved ) ) {
				$result['skipped']++;
				$result['details'][] = "bundle {$bundle->ID}: " . $saved->get_error_message();
				continue;
			}
			update_post_meta( $saved, '_sv_tutor_source_id', (int) $bundle->ID );
			$existing ? $result['updated']++ : $result['created']++;
			$result['details'][] = "bundle {$bundle->ID} -> sv_bundle {$saved} (" . count( $member_ids ) . ' courses)';
		}
		return $result;
	}

	/** Tutor coupons -> Woo coupons (code, discount, restriction, expiry, usage preserved). */
	public static function import_coupons() {
		global $wpdb;
		$result = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'details' => array() );
		$table = self::src( 'coupons' );
		if ( ! $table || ! self::table_exists( $table ) || ! class_exists( 'WC_Coupon' ) ) {
			return $result;
		}
		$coupons = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$apps_table = self::src( 'coupon_applications' );
		$usages_table = self::src( 'coupon_usages' );
		foreach ( (array) $coupons as $row ) {
			$course_ids = array();
			if ( $apps_table && self::table_exists( $apps_table ) ) {
				$refs = $wpdb->get_col( $wpdb->prepare( "SELECT reference_id FROM {$apps_table} WHERE coupon_code = %s", $row->coupon_code ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $refs as $ref ) {
					$sv_id = self::map_course( (int) $ref );
					if ( $sv_id ) {
						$course_ids[] = $sv_id;
					}
				}
			}
			$existing_id = wc_get_coupon_id_by_code( $row->coupon_code );
			$coupon = SV_P2_Commerce::save_coupon( array(
				'coupon_id'     => $existing_id,
				'code'          => $row->coupon_code,
				'discount_type' => $row->discount_type === 'percentage' ? 'percent' : 'fixed_product',
				'amount'        => (float) $row->discount_amount,
				'usage_limit'   => (int) $row->total_usage_limit,
				'expiry'        => $row->expire_date_gmt ? gmdate( 'Y-m-d', strtotime( $row->expire_date_gmt ) ) : '',
				'course_ids'    => $course_ids,
			) );
			if ( is_wp_error( $coupon ) ) {
				$result['skipped']++;
				$result['details'][] = "coupon {$row->coupon_code}: " . $coupon->get_error_message();
				continue;
			}
			// Preserve usage history.
			$used_by = array();
			$usage_count = 0;
			if ( $usages_table && self::table_exists( $usages_table ) ) {
				$usage_rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id FROM {$usages_table} WHERE coupon_code = %s", $row->coupon_code ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$usage_count = count( (array) $usage_rows );
				foreach ( (array) $usage_rows as $u ) {
					$local = self::map_user( (int) $u->user_id );
					if ( $local ) {
						$used_by[] = $local;
					}
				}
			}
			// Replay usage through Woo's own counter so _used_by rows persist
			// (the coupon data store ignores set_used_by on plain save).
			$coupon->set_usage_count( 0 );
			$coupon->save();
			foreach ( $used_by as $uid ) {
				$coupon->increase_usage_count( $uid );
			}
			if ( $usage_count > count( $used_by ) ) {
				$coupon->set_usage_count( $usage_count );
			}
			if ( (int) $row->per_user_usage_limit > 0 ) {
				$coupon->set_usage_limit_per_user( (int) $row->per_user_usage_limit );
			}
			$coupon->save();
			update_post_meta( $coupon->get_id(), '_sv_tutor_coupon_id', (int) $row->id );
			if ( $row->coupon_status !== 'active' ) {
				wp_update_post( array( 'ID' => $coupon->get_id(), 'post_status' => 'draft' ) );
			}
			$existing_id ? $result['updated']++ : $result['created']++;
			$result['details'][] = "coupon {$row->coupon_code} -> WC #{$coupon->get_id()} usage={$usage_count} courses=" . count( $course_ids );
		}
		return $result;
	}

	/** Tutor subscription plans -> sv_plan; subscriptions -> P2A subscription rows. */
	public static function import_subscriptions() {
		global $wpdb;
		$result = array( 'plans' => 0, 'subscriptions' => 0, 'skipped' => 0, 'details' => array() );
		$plans_table = self::src( 'subscription_plans' );
		$subs_table = self::src( 'subscriptions' );
		if ( ! $plans_table || ! self::table_exists( $plans_table ) ) {
			return $result;
		}
		$items_table = self::src( 'subscription_plan_items' );
		$interval_days = array( 'day' => 1, 'week' => 7, 'month' => 30, 'year' => 365 );
		$plan_map = array();
		$plans = $wpdb->get_results( "SELECT * FROM {$plans_table} ORDER BY id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $plans as $plan ) {
			$course_ids = array();
			$all_access = false;
			if ( $items_table && self::table_exists( $items_table ) ) {
				$items = $wpdb->get_results( $wpdb->prepare( "SELECT object_name, object_id FROM {$items_table} WHERE plan_id = %d", (int) $plan->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $items as $item ) {
					if ( $item->object_name === 'course' ) {
						$sv_id = self::map_course( (int) $item->object_id );
						if ( $sv_id ) {
							$course_ids[] = $sv_id;
						}
					} elseif ( in_array( $item->object_name, array( 'all_courses', 'category' ), true ) ) {
						$all_access = true;
					}
				}
			}
			if ( ! $all_access && empty( $course_ids ) ) {
				$all_access = true; // Tutor membership plans without item restrictions cover all courses.
			}
			$duration = max( 1, (int) $plan->recurring_value ) * ( $interval_days[ $plan->recurring_interval ] ?? 30 );
			$existing = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sv_tutor_source_id' WHERE p.post_type = 'sv_plan' AND pm.meta_value = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $plan->id
			) );
			$saved = SV_P2_Subscriptions::save_plan( array(
				'plan_id'       => $existing,
				'name'          => $plan->plan_name,
				'price'         => (float) ( $plan->sale_price !== null && $plan->sale_price !== '' ? $plan->sale_price : $plan->regular_price ),
				'duration_days' => $duration,
				'description'   => (string) $plan->description,
				'all_access'    => $all_access,
				'course_ids'    => $course_ids,
			) );
			if ( is_wp_error( $saved ) ) {
				$result['skipped']++;
				$result['details'][] = "plan {$plan->id}: " . $saved->get_error_message();
				continue;
			}
			update_post_meta( $saved, '_sv_tutor_source_id', (int) $plan->id );
			$plan_map[ (int) $plan->id ] = $saved;
			$result['plans']++;
		}

		if ( $subs_table && self::table_exists( $subs_table ) ) {
			$subs = $wpdb->get_results( "SELECT * FROM {$subs_table} ORDER BY id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$target = SV_DB::table( 'subscriptions' );
			foreach ( (array) $subs as $sub ) {
				$user_id = self::map_user( (int) $sub->user_id );
				$plan_id = $plan_map[ (int) $sub->plan_id ] ?? 0;
				if ( ! $user_id || ! $plan_id ) {
					$result['skipped']++;
					$result['details'][] = "subscription {$sub->id}: unmapped user/plan";
					continue;
				}
				$already = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$target} WHERE user_id = %d AND plan_id = %d AND starts_at = %s", $user_id, $plan_id, $sub->start_date_gmt ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $already ) {
					continue;
				}
				$expires = $sub->end_date_gmt ?: $sub->next_payment_date_gmt;
				$status = in_array( $sub->status, array( 'active', 'trialing' ), true ) && strtotime( $expires ) > time() ? 'active' : 'expired';
				$wpdb->insert( $target, array(
					'user_id'    => $user_id,
					'plan_id'    => $plan_id,
					'order_id'   => 0,
					'status'     => $status,
					'starts_at'  => $sub->start_date_gmt ?: $sub->created_at_gmt,
					'expires_at' => $expires,
					'created_at' => $sub->created_at_gmt ?: current_time( 'mysql' ),
				), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );
				if ( $status === 'active' ) {
					foreach ( SV_P2_Subscriptions::plan_granted_course_ids( $plan_id ) as $course_id ) {
						SV_P2A_Core::enroll_with_expiry( $user_id, $course_id, 'subscription', $expires );
					}
				}
				$result['subscriptions']++;
			}
		}
		return $result;
	}

	/** Tutor orders -> WooCommerce orders (meta _sv_tutor_order_id). */
	public static function import_orders() {
		global $wpdb;
		$result = array( 'created' => 0, 'skipped_existing' => 0, 'skipped_trash' => 0, 'skipped_unmapped' => 0, 'details' => array() );
		$table = self::src( 'orders' );
		$items_table = self::src( 'order_items' );
		if ( ! $table || ! self::table_exists( $table ) || ! function_exists( 'wc_create_order' ) ) {
			return $result;
		}
		$already = array_flip( self::imported_tutor_order_ids() );
		$orders = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		self::suppress_woo_emails( true );
		try {
			foreach ( (array) $orders as $row ) {
				if ( isset( $already[ (int) $row->id ] ) ) {
					$result['skipped_existing']++;
					continue;
				}
				if ( $row->order_status === 'trash' ) {
					$result['skipped_trash']++;
					continue;
				}
				$user_id = self::map_user( (int) $row->user_id );
				$billing = $user_id ? null : self::source_billing( (int) $row->user_id );
				// No local account: still import as a guest order so the sales
				// history is complete; billing fields are filled when known.
				if ( ! $user_id && ( ! $billing || $billing['email'] === '' ) ) {
					$result['details'][] = "order {$row->id}: source user {$row->user_id} imported as guest (no billing email on file)";
				}
				$items = $items_table && self::table_exists( $items_table )
					? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$items_table} WHERE order_id = %d", (int) $row->id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					: array();

				$order = wc_create_order( array( 'customer_id' => $user_id, 'created_via' => 'sv-tutor-import' ) );
				if ( ! $user_id && $billing ) {
					// Deleted source account: keep the history as a guest order with its billing identity.
					if ( $billing['email'] !== '' ) {
						$order->set_billing_email( $billing['email'] );
					}
					$order->set_billing_first_name( $billing['first'] );
					$order->set_billing_last_name( $billing['last'] );
					$order->update_meta_data( '_sv_tutor_user_id', (int) $row->user_id );
					$result['guest_orders'] = ( $result['guest_orders'] ?? 0 ) + 1;
				}
				foreach ( (array) $items as $item ) {
					$line_total = $item->sale_price !== null && $item->sale_price !== '' ? (float) $item->sale_price : (float) $item->regular_price;
					$sv_course = self::map_course( (int) $item->item_id );
					$sv_bundle = $sv_course ? 0 : self::map_bundle( (int) $item->item_id );
					$product_id = 0;
					$name = '';
					if ( $sv_course ) {
						$product_id = SV_Enrollment::product_id( $sv_course );
						$name = get_the_title( $sv_course );
					} elseif ( $sv_bundle ) {
						$product_id = (int) get_post_meta( $sv_bundle, '_sv_bundle_product_id', true );
						$name = get_the_title( $sv_bundle );
					} else {
						$name = sprintf( __( 'Legacy Tutor item #%d (course removed)', 'skillzversity-lms' ), (int) $item->item_id );
					}
					$line = new WC_Order_Item_Product();
					$line->set_name( $name );
					$line->set_quantity( 1 );
					if ( $product_id ) {
						$line->set_product_id( $product_id );
					}
					$line->set_subtotal( $line_total );
					$line->set_total( $line_total );
					$line->add_meta_data( '_sv_tutor_item_id', (int) $item->item_id, true );
					if ( $sv_course ) {
						$line->add_meta_data( '_sv_course_id', $sv_course, true );
					}
					if ( $sv_bundle ) {
						$line->add_meta_data( '_sv_bundle_id', $sv_bundle, true );
					}
					$order->add_item( $line );
				}
				if ( $row->coupon_code ) {
					$coupon_item = new WC_Order_Item_Coupon();
					$coupon_item->set_code( $row->coupon_code );
					$coupon_item->set_discount( (float) ( $row->discount_amount ?? $row->coupon_amount ?? 0 ) );
					$order->add_item( $coupon_item );
				}
				$order->set_discount_total( (float) ( $row->discount_amount ?? $row->coupon_amount ?? 0 ) );
				$order->set_total( (float) $row->total_price );
				$method = $row->payment_method ? sanitize_text_field( $row->payment_method ) : 'tutor-legacy';
				$order->set_payment_method( $method );
				$order->set_payment_method_title( ucfirst( $method ) . ' (Tutor)' );
				if ( $row->transaction_id ) {
					$order->set_transaction_id( $row->transaction_id );
				}
				$order->set_date_created( strtotime( $row->created_at_gmt . ' UTC' ) );
				if ( $row->updated_at_gmt ) {
					$order->set_date_modified( strtotime( $row->updated_at_gmt . ' UTC' ) );
				}
				$order->update_meta_data( '_sv_tutor_order_id', (int) $row->id );
				$order->update_meta_data( '_sv_tutor_payment_status', $row->payment_status );
				$order->update_meta_data( '_sv_tutor_order_status', $row->order_status );
				$order->update_meta_data( '_sv_legacy_import', 1 );
				$status = 'pending';
				if ( $row->order_status === 'completed' && $row->payment_status === 'paid' ) {
					$status = 'completed';
					$order->set_date_paid( strtotime( $row->created_at_gmt . ' UTC' ) );
					$order->set_date_completed( strtotime( $row->created_at_gmt . ' UTC' ) );
				} elseif ( $row->order_status === 'cancelled' ) {
					$status = 'cancelled';
				}
				$order->set_status( $status, __( 'Imported from Tutor LMS history.', 'skillzversity-lms' ) );
				$order->save();
				$result['created']++;
				if ( count( $result['details'] ) < 5 ) {
					$result['details'][] = "tutor order {$row->id} -> WC #{$order->get_id()} user={$user_id} total={$row->total_price} status={$status}";
				}
			}
		} finally {
			self::suppress_woo_emails( false );
		}
		return $result;
	}

	private static function suppress_woo_emails( $on ) {
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return;
		}
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$filter = 'woocommerce_email_enabled_' . $email->id;
			if ( $on ) {
				add_filter( $filter, '__return_false' );
			} else {
				remove_filter( $filter, '__return_false' );
			}
		}
	}

	// =====================================================================
	// Run + admin
	// =====================================================================

	/** Run all steps. @return array report */
	public static function run() {
		$report = array(
			'source_prefix' => self::source_prefix(),
			'source_counts' => self::source_counts(),
			'before'        => self::target_counts(),
		);
		$report['bundles'] = self::import_bundles();
		$report['coupons'] = self::import_coupons();
		$report['subscriptions'] = self::import_subscriptions();
		$report['orders'] = self::import_orders();
		$report['after'] = self::target_counts();
		$report['ran_at'] = current_time( 'mysql' );
		update_option( 'sv_p2a_history_import_report', $report, false );
		delete_transient( 'sv_p2_course_order_count' );
		return $report;
	}

	public static function target_counts() {
		global $wpdb;
		$counts = array(
			'woo_orders_total'   => 0,
			'legacy_orders'      => count( self::imported_tutor_order_ids() ),
			'woo_coupons'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_coupon'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'plans'              => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_plan'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'subscriptions'      => 0,
			'bundles'            => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sv_bundle'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( function_exists( 'wc_get_orders' ) ) {
			$all = wc_get_orders( array( 'limit' => 1, 'paginate' => true, 'status' => array_keys( wc_get_order_statuses() ) ) );
			$counts['woo_orders_total'] = $all ? (int) $all->total : 0;
		}
		$sub_table = SV_DB::table( 'subscriptions' );
		if ( self::table_exists( $sub_table ) ) {
			$counts['subscriptions'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$sub_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $counts;
	}

	public static function handle_run() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2a_run_history_import' );
		@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$report = self::run();
		SV_P2A_Core::redirect_with_msg(
			'sv-p2a-history',
			sprintf(
				__( 'Import complete: %1$d orders, %2$d coupons, %3$d bundles, %4$d plans, %5$d subscriptions.', 'skillzversity-lms' ),
				$report['orders']['created'],
				$report['coupons']['created'] + $report['coupons']['updated'],
				$report['bundles']['created'] + $report['bundles']['updated'],
				$report['subscriptions']['plans'],
				$report['subscriptions']['subscriptions']
			)
		);
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$source = self::source_counts();
		$target = self::target_counts();
		$report = get_option( 'sv_p2a_history_import_report' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Tutor History Import', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<p><?php esc_html_e( 'Imports Tutor LMS commerce history (orders, coupons, subscription plans/subscriptions, course bundles) into WooCommerce and the Skillzversity LMS. Orders become real Woo orders tagged with their Tutor order ID. Safe to re-run: already-imported rows are skipped, and no customer emails are sent during import.', 'skillzversity-lms' ); ?></p>
			<p><?php echo esc_html( sprintf( __( 'Source tables: %s', 'skillzversity-lms' ), self::source_prefix() ? self::source_prefix() . 'tutor_*' : __( 'not found', 'skillzversity-lms' ) ) ); ?></p>
			<table class="widefat striped" style="max-width:720px;">
				<thead><tr><th><?php esc_html_e( 'Data', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Tutor source', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'In new LMS now', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
					<tr><td><?php esc_html_e( 'Orders', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( number_format_i18n( $source['orders'] ) ); ?></td><td><?php echo esc_html( sprintf( __( '%1$d imported (%2$d Woo orders total)', 'skillzversity-lms' ), $target['legacy_orders'], $target['woo_orders_total'] ) ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Coupons', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( number_format_i18n( $source['coupons'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $target['woo_coupons'] ) ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Subscription plans', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( number_format_i18n( $source['subscription_plans'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $target['plans'] ) ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Subscriptions', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( number_format_i18n( $source['subscriptions'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $target['subscriptions'] ) ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Course bundles', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( number_format_i18n( $source['bundles'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $target['bundles'] ) ); ?></td></tr>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;" onsubmit="return confirm('<?php echo esc_js( __( 'Run the Tutor history import now?', 'skillzversity-lms' ) ); ?>');">
				<?php wp_nonce_field( 'sv_p2a_run_history_import' ); ?>
				<input type="hidden" name="action" value="sv_p2a_run_history_import">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Run import', 'skillzversity-lms' ); ?></button>
			</form>
			<?php if ( is_array( $report ) ) : ?>
				<h2><?php esc_html_e( 'Last run', 'skillzversity-lms' ); ?></h2>
				<p><?php echo esc_html( $report['ran_at'] ); ?></p>
				<pre style="background:#fff;border:1px solid #dcdcde;padding:12px;overflow:auto;max-height:400px;"><?php echo esc_html( wp_json_encode( $report, JSON_PRETTY_PRINT ) ); ?></pre>
			<?php endif; ?>
		</div>
		<?php
	}
}
