<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: Courses + Course Builder.
 *
 * Segment 1 of the Tutor admin replica:
 *  - page_courses(): Tutor Courses list (courses + bundles, counted status
 *    filters, bulk actions, inline status dropdowns, duplicate).
 *  - page_builder(): full-screen 3-step builder (Basics / Curriculum /
 *    Additional) with lesson, quiz, assignment and live-lesson editors,
 *    AI generation, bundle mode and publish flow.
 *
 * All writes go through AJAX actions named svr_* guarded by
 * SV_Replica_Core::check_ajax() + per-course ownership checks. Curriculum
 * structure is saved via SV_CPT::save_curriculum(); quiz questions and
 * settings via SV_Replica_Quiz; bundles via SV_P2_Commerce::save_bundle();
 * prices via SV_P2A_Core::sync_product().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Courses {

	const PER_PAGE = 20;

	public static function register() {
		$actions = array(
			'svr_course_status'      => 'ajax_course_status',
			'svr_course_duplicate'   => 'ajax_course_duplicate',
			'svr_course_delete'      => 'ajax_course_delete',
			'svr_builder_load'       => 'ajax_builder_load',
			'svr_course_save_basics' => 'ajax_save_basics',
			'svr_course_publish'     => 'ajax_publish',
			'svr_curriculum_save'    => 'ajax_curriculum_save',
			'svr_item_create'        => 'ajax_item_create',
			'svr_item_duplicate'     => 'ajax_item_duplicate',
			'svr_item_delete'        => 'ajax_item_delete',
			'svr_item_load'          => 'ajax_item_load',
			'svr_lesson_save'        => 'ajax_lesson_save',
			'svr_quiz_save'          => 'ajax_quiz_save',
			'svr_assignment_save'    => 'ajax_assignment_save',
			'svr_live_save'          => 'ajax_live_save',
			'svr_live_create_meeting' => 'ajax_live_create_meeting',
			'svr_course_ai'          => 'ajax_ai',
			'svr_add_category'       => 'ajax_add_category',
			'svr_bundle_save'        => 'ajax_bundle_save',
			'svr_oembed'             => 'ajax_oembed',
		);
		foreach ( $actions as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private static function builder_url( $course_id = 0, $bundle = false, $step = '' ) {
		$args = array( 'page' => 'sv-course-builder' );
		if ( $course_id ) {
			$args['course_id'] = (int) $course_id;
		}
		if ( $bundle ) {
			$args['bundle'] = 1;
		}
		if ( $step ) {
			$args['step'] = $step;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	private static function list_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'sv-courses' ), $args ), admin_url( 'admin.php' ) );
	}

	/** Can the current user manage this course/bundle post? */
	private static function can_manage_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) || current_user_can( 'sv_manage_all_courses' ) ) {
			return true;
		}
		if ( 'sv_bundle' === $post->post_type ) {
			return (int) $post->post_author === get_current_user_id();
		}
		return SV_Replica_Core::can_manage_course( (int) $post_id );
	}

	private static function guard_post( $post_id ) {
		if ( ! self::can_manage_post( $post_id ) ) {
			SV_Replica_Core::json_err( __( 'Course not found or not yours to edit.', 'skillzversity-lms' ), 403 );
		}
	}

	/** Builder-matrix visibility for a field key (Admin/Instructor columns). */
	private static function field_visible( $key ) {
		$matrix = SV_Replica_Core::settings_get( 'builder_matrix', array() );
		if ( ! is_array( $matrix ) || ! isset( $matrix[ $key ] ) ) {
			return true;
		}
		if ( 'price' === $key && ! self::can_view_financials() ) {
			return false;
		}
		$role = ( current_user_can( 'manage_options' ) || current_user_can( 'sv_manage_all_courses' ) ) ? 'admin' : 'instructor';
		return ! empty( $matrix[ $key ][ $role ] );
	}

	/** Curriculum counts for one course (meta-cache friendly). */
	private static function curriculum_counts( $course_id ) {
		$counts = array( 'topics' => 0, 'lessons' => 0, 'quizzes' => 0, 'assignments' => 0, 'live' => 0 );
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			$counts['topics']++;
			foreach ( $topic['items'] as $item ) {
				switch ( $item['type'] ) {
					case 'quiz':
						$counts['quizzes']++;
						break;
					case 'assignment':
						$counts['assignments']++;
						break;
					case 'live':
						$counts['live']++;
						break;
					default:
						$counts['lessons']++;
				}
			}
		}
		return $counts;
	}

	/** Course/bundle IDs owned by a user (author, instructor, multi-instructor). */
	private static function own_post_ids( $user_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sv_instructor_id'
			 WHERE p.post_type IN ('sv_course','sv_bundle') AND (p.post_author = %d OR m.meta_value = %d)",
			(int) $user_id,
			(int) $user_id
		) );
		$multi = $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sv_instructors' AND meta_value LIKE %s",
			'%"' . (int) $user_id . '"%'
		) );
		return array_values( array_unique( array_map( 'absint', array_merge( (array) $ids, (array) $multi ) ) ) );
	}

	private static function can_view_financials() {
		return class_exists( 'SV_LMS' ) ? SV_LMS::can_view_financials() : current_user_can( 'manage_options' );
	}

	private static function list_price_html( $post ) {
		if ( ! self::can_view_financials() ) {
			return esc_html__( 'Hidden', 'skillzversity-lms' );
		}
		if ( 'sv_bundle' === $post->post_type ) {
			$price = (float) get_post_meta( $post->ID, '_sv_bundle_price', true );
			return $price > 0 ? SV_Replica_Core::money( $price ) : esc_html__( 'Free', 'skillzversity-lms' );
		}
		if ( 'paid' !== SV_Enrollment::price_type( $post->ID ) ) {
			return esc_html__( 'Free', 'skillzversity-lms' );
		}
		$html = SV_WooCommerce::price_html( $post->ID );
		if ( '' !== $html ) {
			return $html;
		}
		$regular = (float) get_post_meta( $post->ID, '_sv_regular_price', true );
		return $regular > 0 ? SV_Replica_Core::money( $regular ) : esc_html__( 'Free', 'skillzversity-lms' );
	}

	/** Instructor publish gate: returns target status for a publish request. */
	private static function publish_target_status( $post ) {
		if ( current_user_can( 'manage_options' ) || current_user_can( 'sv_manage_all_courses' ) ) {
			return 'publish';
		}
		$can_publish = SV_Replica_Core::settings_get( 'instructor_publish_course', 1 );
		$needs_review = SV_Replica_Core::settings_get( 'instructor_publish_review', 0 );
		if ( empty( $can_publish ) || ! empty( $needs_review ) ) {
			return 'pending';
		}
		return 'publish';
	}

	/** Apply a status transition (publish honours schedule + visibility). */
	private static function apply_status( $post_id, $status ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'sv_not_found', __( 'Course not found.', 'skillzversity-lms' ) );
		}
		switch ( $status ) {
			case 'trash':
				return wp_trash_post( $post_id ) ? 'trash' : new WP_Error( 'sv_trash_failed', __( 'Could not move to trash.', 'skillzversity-lms' ) );
			case 'restore':
				$restored = wp_untrash_post( $post_id );
				if ( ! $restored ) {
					return new WP_Error( 'sv_restore_failed', __( 'Could not restore.', 'skillzversity-lms' ) );
				}
				wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
				return 'draft';
			case 'publish':
				$target = self::publish_target_status( $post );
				if ( 'pending' === $target ) {
					wp_update_post( array( 'ID' => $post_id, 'post_status' => 'pending' ) );
					return 'pending';
				}
				if ( 'private' === (string) get_post_meta( $post_id, '_sv_visibility', true ) ) {
					wp_update_post( array( 'ID' => $post_id, 'post_status' => 'private' ) );
					return 'private';
				}
				$schedule = (string) get_post_meta( $post_id, '_sv_schedule_at', true );
				if ( $schedule && strtotime( $schedule ) > time() ) {
					wp_update_post( array(
						'ID'            => $post_id,
						'post_status'   => 'future',
						'post_date'     => $schedule,
						'post_date_gmt' => get_gmt_from_date( $schedule ),
					) );
					return 'future';
				}
				wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
				return 'publish';
			case 'pending':
			case 'draft':
			case 'private':
				wp_update_post( array( 'ID' => $post_id, 'post_status' => $status ) );
				return $status;
		}
		return new WP_Error( 'sv_bad_status', __( 'Unknown status.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// Courses list
	// ---------------------------------------------------------------------

	public static function page_courses() {
		self::maybe_handle_post();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$type      = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'all';
		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all';
		$category  = isset( $_GET['category'] ) ? absint( $_GET['category'] ) : 0;
		$date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
		$date_to   = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '';
		$search    = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';
		$orderby   = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date';
		$order     = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$notice    = isset( $_GET['svr_notice'] ) ? sanitize_key( wp_unslash( $_GET['svr_notice'] ) ) : '';
		$notice_n  = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $type, array( 'all', 'courses', 'bundles' ), true ) ) {
			$type = 'all';
		}
		if ( ! in_array( $status, array( 'all', 'mine', 'publish', 'draft', 'pending', 'future', 'private', 'trash' ), true ) ) {
			$status = 'all';
		}
		$post_types = 'courses' === $type ? array( 'sv_course' ) : ( 'bundles' === $type ? array( 'sv_bundle' ) : array( 'sv_course', 'sv_bundle' ) );

		// Instructor scoping.
		$visible  = SV_Replica_Core::visible_course_ids();
		$scope_in = null;
		if ( null !== $visible ) {
			global $wpdb;
			$own_bundles = $wpdb->get_col( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'sv_bundle' AND post_author = %d",
				get_current_user_id()
			) );
			$scope_in = array_values( array_unique( array_merge( $visible, array_map( 'absint', (array) $own_bundles ) ) ) );
			if ( ! $scope_in ) {
				$scope_in = array( 0 );
			}
		}
		$mine_ids = 'mine' === $status ? self::own_post_ids( get_current_user_id() ) : null;

		$query_args = array(
			'post_type'           => $post_types,
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $paged,
			'orderby'             => 'title' === $orderby ? 'title' : 'date',
			'order'               => 'asc' === $order ? 'ASC' : 'DESC',
			'ignore_sticky_posts' => true,
		);
		if ( 'all' === $status || 'mine' === $status ) {
			$query_args['post_status'] = array( 'publish', 'draft', 'pending', 'future', 'private' );
		} else {
			$query_args['post_status'] = $status;
		}
		if ( null !== $mine_ids ) {
			$query_args['post__in'] = $mine_ids ? $mine_ids : array( 0 );
		} elseif ( null !== $scope_in ) {
			$query_args['post__in'] = $scope_in;
		}
		if ( $category ) {
			$query_args['tax_query'] = array( array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'taxonomy' => 'sv_course_category',
				'field'    => 'term_id',
				'terms'    => $category,
			) );
		}
		if ( $date_from || $date_to ) {
			$range = array( 'inclusive' => true );
			if ( $date_from ) {
				$range['after'] = $date_from . ' 00:00:00';
			}
			if ( $date_to ) {
				$range['before'] = $date_to . ' 23:59:59';
			}
			$query_args['date_query'] = array( $range );
		}
		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$started = microtime( true );
		$query   = new WP_Query( $query_args );
		$posts   = $query->posts;
		$total   = (int) $query->found_posts;

		// Batch warm caches: meta, terms, authors (no N+1).
		$ids = wp_list_pluck( $posts, 'ID' );
		if ( $ids ) {
			update_postmeta_cache( $ids );
			update_object_term_cache( $ids, 'sv_course_category' );
		}
		$authors = array();
		$author_ids = array_values( array_unique( array_map( 'absint', wp_list_pluck( $posts, 'post_author' ) ) ) );
		if ( $author_ids ) {
			foreach ( get_users( array( 'include' => $author_ids ) ) as $user ) {
				$authors[ $user->ID ] = $user;
			}
		}

		// Status counts in one GROUP BY query (+ Mine).
		$counts = self::status_counts( $post_types, $scope_in );

		$actions = '<a class="sv-rp__btn sv-rp__btn--outline" href="' . esc_url( self::builder_url( 0, true ) ) . '">' . esc_html__( 'New Bundle', 'skillzversity-lms' ) . '</a>'
			. '<a class="sv-rp__btn sv-rp__btn--primary" href="' . esc_url( self::builder_url() ) . '">' . esc_html__( 'New Course', 'skillzversity-lms' ) . '</a>';
		SV_Replica_Core::page_open( __( 'Courses', 'skillzversity-lms' ), $actions );

		if ( 'bulk_done' === $notice && $notice_n > 0 ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf(
				/* translators: %d: item count */
				_n( '%d item updated.', '%d items updated.', $notice_n, 'skillzversity-lms' ),
				$notice_n
			) ) . '</p></div>';
		}

		$bulk = 'trash' === $status
			? array( 'restore' => __( 'Restore', 'skillzversity-lms' ), 'delete' => __( 'Delete Permanently', 'skillzversity-lms' ) )
			: array(
				'publish' => __( 'Publish', 'skillzversity-lms' ),
				'pending' => __( 'Pending', 'skillzversity-lms' ),
				'draft'   => __( 'Draft', 'skillzversity-lms' ),
				'trash'   => __( 'Trash', 'skillzversity-lms' ),
			);

		$categories = get_terms( array( 'taxonomy' => 'sv_course_category', 'hide_empty' => false, 'orderby' => 'name' ) );
		$cat_options = array( 0 => __( 'All Categories', 'skillzversity-lms' ) );
		if ( ! is_wp_error( $categories ) ) {
			foreach ( $categories as $term ) {
				$cat_options[ $term->term_id ] = $term->name;
			}
		}

		ob_start();
		SV_Replica_Core::counted_select( 'type', $type, array(
			'all'     => __( 'Courses & Bundles', 'skillzversity-lms' ),
			'courses' => __( 'Courses', 'skillzversity-lms' ),
			'bundles' => __( 'Bundles', 'skillzversity-lms' ),
		), __( 'Type', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'status', $status, array(
			'all'     => array( __( 'All', 'skillzversity-lms' ), $counts['all'] ),
			'mine'    => array( __( 'Mine', 'skillzversity-lms' ), $counts['mine'] ),
			'publish' => array( __( 'Published', 'skillzversity-lms' ), $counts['publish'] ),
			'draft'   => array( __( 'Draft', 'skillzversity-lms' ), $counts['draft'] ),
			'pending' => array( __( 'Pending', 'skillzversity-lms' ), $counts['pending'] ),
			'future'  => array( __( 'Scheduled', 'skillzversity-lms' ), $counts['future'] ),
			'private' => array( __( 'Private', 'skillzversity-lms' ), $counts['private'] ),
			'trash'   => array( __( 'Trash', 'skillzversity-lms' ), $counts['trash'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		SV_Replica_Core::counted_select( 'category', $category, $cat_options, __( 'Category', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_from', $date_from, __( 'Publish Date — From', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_to', $date_to, __( 'Publish Date — To', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		$has_filters = ( 'all' !== $type || 'all' !== $status || $category || $date_from || $date_to || '' !== $search );

		echo '<form method="post" action="' . esc_url( self::list_url() ) . '">';
		wp_nonce_field( 'sv_replica_bulk' );
		echo '<input type="hidden" name="page" value="sv-courses">';
		SV_Replica_Core::toolbar( array(
			'bulk'               => $bulk,
			'search'             => $search,
			'search_placeholder' => __( 'Search courses…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $has_filters,
		) );

		if ( ! $posts ) {
			if ( '' !== $search || $has_filters ) {
				SV_Replica_Core::empty_state(
					__( 'No Courses Found. Try using different keywords.', 'skillzversity-lms' ),
					'<a class="sv-rp__btn sv-rp__btn--outline" href="' . esc_url( self::list_url() ) . '">' . esc_html__( 'Clear All', 'skillzversity-lms' ) . '</a>'
				);
			} else {
				SV_Replica_Core::empty_state(
					__( 'No Data Found.', 'skillzversity-lms' ),
					'<a class="sv-rp__btn sv-rp__btn--primary" href="' . esc_url( self::builder_url() ) . '">' . esc_html__( 'New Course', 'skillzversity-lms' ) . '</a>'
				);
			}
		} else {
			SV_Replica_Core::table_open( array(
				'title'      => array( __( 'Title', 'skillzversity-lms' ), true ),
				'categories' => array( __( 'Categories', 'skillzversity-lms' ), false ),
				'price'      => array( __( 'Price', 'skillzversity-lms' ), false ),
				'author'     => array( __( 'Author', 'skillzversity-lms' ), false ),
				'date'       => array( __( 'Date', 'skillzversity-lms' ), true ),
				'actions'    => array( __( 'Actions', 'skillzversity-lms' ), false, 'sv-rp__col-actions' ),
			), $orderby, $order );

			foreach ( $posts as $post ) {
				$is_bundle = 'sv_bundle' === $post->post_type;
				$edit_url  = self::builder_url( $post->ID, $is_bundle );
				$thumb     = get_the_post_thumbnail_url( $post->ID, 'thumbnail' );
				echo '<tr>';
				echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . (int) $post->ID . '"></td>';

				// Title cell.
				echo '<td><div class="svr-course-cell">';
				if ( $thumb ) {
					echo '<img class="svr-course-thumb" src="' . esc_url( $thumb ) . '" alt="">';
				} else {
					echo '<span class="svr-course-thumb svr-course-thumb--empty" aria-hidden="true"></span>';
				}
				echo '<div><a class="svr-course-title" href="' . esc_url( $edit_url ) . '">' . esc_html( $post->post_title ?: __( '(no title)', 'skillzversity-lms' ) ) . '</a>';
				if ( $is_bundle ) {
					$bundle_count = count( SV_P2_Commerce::bundle_courses( $post->ID ) );
					echo '<div class="sv-rp__meta-line">' . SV_Replica_Core::badge( sprintf( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
						/* translators: %d: course count */
						_n( '%d Course', '%d Courses', $bundle_count, 'skillzversity-lms' ),
						$bundle_count
					), 'purple' ) . '</div>';
				} else {
					$c = self::curriculum_counts( $post->ID );
					echo '<div class="sv-rp__meta-line svr-course-meta">'
						. '<span title="' . esc_attr__( 'Topics', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-category"></span> ' . esc_html__( 'Topic:', 'skillzversity-lms' ) . ' ' . (int) $c['topics'] . '</span>'
						. '<span title="' . esc_attr__( 'Lessons', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-media-text"></span> ' . esc_html__( 'Lesson:', 'skillzversity-lms' ) . ' ' . (int) $c['lessons'] . '</span>'
						. '<span title="' . esc_attr__( 'Quizzes', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-editor-help"></span> ' . esc_html__( 'Quiz:', 'skillzversity-lms' ) . ' ' . (int) $c['quizzes'] . '</span>'
						. '<span title="' . esc_attr__( 'Assignments', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-clipboard"></span> ' . esc_html__( 'Assignment:', 'skillzversity-lms' ) . ' ' . (int) $c['assignments'] . '</span>'
						. '</div>';
				}
				echo '</div></div></td>';

				// Categories.
				$terms = get_the_terms( $post->ID, 'sv_course_category' );
				echo '<td>' . ( $terms && ! is_wp_error( $terms ) ? esc_html( implode( ', ', wp_list_pluck( $terms, 'name' ) ) ) : '—' ) . '</td>';

				// Price.
				echo '<td>' . self::list_price_html( $post ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- price_html escapes/formats.

				// Author.
				$author = $authors[ $post->post_author ] ?? null;
				echo '<td><span class="svr-author-cell">' . SV_Replica_Core::avatar( $author, 28 ) . ' ' . esc_html( $author ? $author->display_name : '—' ) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- avatar() escapes.

				// Date.
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $post->post_date ) ) . '</td>';

				// Status dropdown + View + kebab.
				echo '<td class="sv-rp__col-actions"><span class="svr-row-actions">';
				if ( 'trash' === $post->post_status ) {
					SV_Replica_Core::status_dropdown( 'svr_course_status', $post->ID, 'trash', array(
						'trash'   => __( 'Trash', 'skillzversity-lms' ),
						'restore' => __( 'Restore', 'skillzversity-lms' ),
					) );
					SV_Replica_Core::kebab( array(
						array( __( 'Restore', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_course_status', 'data-id' => $post->ID, 'data-status' => 'restore', 'data-reload' => '1' ), false ),
						array( __( 'Delete Permanently', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_course_delete', 'data-id' => $post->ID, 'data-confirm' => __( 'Delete this permanently? This cannot be undone.', 'skillzversity-lms' ), 'data-reload' => '1' ), true ),
					) );
				} else {
					$options = array(
						'publish' => __( 'Publish', 'skillzversity-lms' ),
						'pending' => __( 'Pending', 'skillzversity-lms' ),
						'draft'   => __( 'Draft', 'skillzversity-lms' ),
						'private' => __( 'Private', 'skillzversity-lms' ),
						'trash'   => __( 'Trash', 'skillzversity-lms' ),
					);
					if ( 'future' === $post->post_status ) {
						$options = array( 'future' => __( 'Scheduled', 'skillzversity-lms' ) ) + $options;
					}
					SV_Replica_Core::status_dropdown( 'svr_course_status', $post->ID, $post->post_status, $options );
					$view_url = 'publish' === $post->post_status ? get_permalink( $post->ID ) : get_preview_post_link( $post->ID );
					echo '<a class="sv-rp__link" href="' . esc_url( $view_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'skillzversity-lms' ) . '</a>';
					SV_Replica_Core::kebab( array(
						array( __( 'Edit', 'skillzversity-lms' ), $edit_url, array(), false ),
						array( __( 'Duplicate', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_course_duplicate', 'data-id' => $post->ID, 'data-reload' => '1' ), false ),
					) );
				}
				echo '</span></td>';
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		}
		echo '</form>';

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			echo '<!-- svr courses render: ' . esc_html( number_format_i18n( ( microtime( true ) - $started ) * 1000, 1 ) ) . 'ms -->';
		}
		SV_Replica_Core::page_close();
	}

	/** One GROUP BY for status counts + one Mine count. */
	private static function status_counts( $post_types, $scope_in ) {
		global $wpdb;
		$counts = array( 'all' => 0, 'mine' => 0, 'publish' => 0, 'draft' => 0, 'pending' => 0, 'future' => 0, 'private' => 0, 'trash' => 0 );
		$types  = implode( ',', array_map( function ( $t ) use ( $wpdb ) { return $wpdb->prepare( '%s', $t ); }, $post_types ) );
		$scope  = '';
		if ( null !== $scope_in ) {
			$scope = ' AND ID IN (' . implode( ',', array_map( 'absint', $scope_in ) ) . ')';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $types/$scope built from sanitized values above.
		$rows = $wpdb->get_results( "SELECT post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type IN ({$types}) AND post_status IN ('publish','draft','pending','future','private','trash'){$scope} GROUP BY post_status" );
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row->post_status ] ) ) {
				$counts[ $row->post_status ] = (int) $row->n;
			}
		}
		$counts['all'] = $counts['publish'] + $counts['draft'] + $counts['pending'] + $counts['future'] + $counts['private'];
		$mine = self::own_post_ids( get_current_user_id() );
		if ( $mine ) {
			$counts['mine'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ({$types}) AND post_status IN ('publish','draft','pending','future','private') AND ID IN (" . implode( ',', array_map( 'absint', $mine ) ) . ')' );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $counts;
	}

	/** POST handling for the list form: bulk actions + filter PRG redirect. */
	private static function maybe_handle_post() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified below.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_replica_bulk' ) ) {
			return;
		}
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			return;
		}
		$filters = array();
		foreach ( array( 'type', 'status', 'category', 'date_from', 'date_to', 'search', 'orderby', 'order' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ) {
				$filters[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		$action = isset( $_POST['svr_bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['svr_bulk_action'] ) ) : '';
		if ( '' === $action ) {
			wp_safe_redirect( self::list_url( $filters ) );
			exit;
		}
		$ids = isset( $_POST['svr_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['svr_ids'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$done = 0;
		foreach ( $ids as $id ) {
			if ( ! $id || ! self::can_manage_post( $id ) ) {
				continue;
			}
			if ( 'delete' === $action ) {
				if ( wp_delete_post( $id, true ) ) {
					$done++;
				}
				continue;
			}
			$result = self::apply_status( $id, $action );
			if ( ! is_wp_error( $result ) ) {
				$done++;
			}
		}
		wp_safe_redirect( self::list_url( array_merge( $filters, array( 'svr_notice' => 'bulk_done', 'n' => $done ) ) ) );
		exit;
	}

	// ---------------------------------------------------------------------
	// Course builder (full-screen)
	// ---------------------------------------------------------------------

	public static function page_builder() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing params.
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
		$bundle    = isset( $_GET['bundle'] ) && '1' === sanitize_key( wp_unslash( $_GET['bundle'] ) );
		$step      = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : 'basics';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$post = $course_id ? get_post( $course_id ) : null;
		if ( $post && 'sv_bundle' === $post->post_type ) {
			$bundle = true;
		}
		if ( $course_id && ( ! $post || ! self::can_manage_post( $course_id ) ) ) {
			SV_Replica_Core::page_open( __( 'Course Builder', 'skillzversity-lms' ) );
			SV_Replica_Core::empty_state( __( 'Course not found or not yours to edit.', 'skillzversity-lms' ), '<a class="sv-rp__btn sv-rp__btn--primary" href="' . esc_url( self::list_url() ) . '">' . esc_html__( 'Back to Courses', 'skillzversity-lms' ) . '</a>' );
			SV_Replica_Core::page_close();
			return;
		}
		if ( ! in_array( $step, array( 'basics', 'curriculum', 'additional' ), true ) ) {
			$step = 'basics';
		}
		$is_admin = current_user_can( 'manage_options' );
		?>
		<div class="svr-builder" id="svr-builder" data-course-id="<?php echo (int) $course_id; ?>" data-bundle="<?php echo $bundle ? '1' : '0'; ?>" data-step="<?php echo esc_attr( $step ); ?>">
			<div class="svr-builder__topbar">
				<div class="svr-builder__brand"><span class="svr-builder__logo">S</span> <?php esc_html_e( 'Skillzversity', 'skillzversity-lms' ); ?></div>
				<nav class="svr-builder__steps" aria-label="<?php esc_attr_e( 'Builder steps', 'skillzversity-lms' ); ?>">
					<button type="button" class="svr-b__step" data-step="basics"><span class="svr-b__step-num">1</span> <?php esc_html_e( 'Basics', 'skillzversity-lms' ); ?></button>
					<button type="button" class="svr-b__step" data-step="curriculum"><span class="svr-b__step-num">2</span> <?php echo esc_html( $bundle ? __( 'Courses', 'skillzversity-lms' ) : __( 'Curriculum', 'skillzversity-lms' ) ); ?></button>
					<button type="button" class="svr-b__step" data-step="additional"><span class="svr-b__step-num">3</span> <?php esc_html_e( 'Additional', 'skillzversity-lms' ); ?></button>
				</nav>
				<div class="svr-builder__top-actions">
					<span class="svr-builder__status" id="svr-builder-status"></span>
					<button type="button" class="svr-b__ai-btn" id="svr-ai-open">✦ <?php esc_html_e( 'Generate with AI', 'skillzversity-lms' ); ?></button>
					<a class="svr-rp__btn sv-rp__btn--outline" id="svr-preview" href="#" target="_blank" rel="noopener" hidden><?php esc_html_e( 'Preview', 'skillzversity-lms' ); ?></a>
					<span class="svr-b__split">
						<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-publish-main"><?php esc_html_e( 'Publish', 'skillzversity-lms' ); ?></button>
						<button type="button" class="sv-rp__btn sv-rp__btn--primary svr-b__split-toggle" id="svr-publish-toggle" aria-haspopup="true" aria-expanded="false">▾</button>
						<span class="svr-b__split-menu" id="svr-publish-menu" hidden>
							<button type="button" data-publish-mode="draft"><?php esc_html_e( 'Switch to Draft', 'skillzversity-lms' ); ?></button>
							<button type="button" class="is-danger" data-publish-mode="trash"><?php esc_html_e( 'Move to Trash', 'skillzversity-lms' ); ?></button>
						</span>
					</span>
					<a class="svr-builder__exit" href="<?php echo esc_url( self::list_url() ); ?>" aria-label="<?php esc_attr_e( 'Exit builder', 'skillzversity-lms' ); ?>">✕ <?php esc_html_e( 'Exit', 'skillzversity-lms' ); ?></a>
				</div>
			</div>

			<div class="svr-builder__body">
				<!-- ============ BASICS ============ -->
				<section class="svr-b__panel" data-step-panel="basics">
					<div class="svr-b__layout">
						<div class="svr-b__main">
							<div class="sv-rp__card">
								<label class="svr-b__label" for="svr-b-title"><?php echo esc_html( $bundle ? __( 'Bundle Title', 'skillzversity-lms' ) : __( 'Course Title', 'skillzversity-lms' ) ); ?></label>
								<div class="svr-b__title-row">
									<input type="text" class="sv-rp__input svr-b__title" id="svr-b-title" data-svr-field="title" placeholder="<?php esc_attr_e( 'Enter a title…', 'skillzversity-lms' ); ?>">
									<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-b-title-ai" title="<?php esc_attr_e( 'Generate title ideas with AI', 'skillzversity-lms' ); ?>">✦</button>
								</div>
								<div class="svr-b__slug-row">
									<span><?php esc_html_e( 'Course URL:', 'skillzversity-lms' ); ?> <?php echo esc_html( trailingslashit( home_url( 'courses' ) ) ); ?></span>
									<input type="text" class="sv-rp__input svr-b__slug" id="svr-b-slug" aria-label="<?php esc_attr_e( 'Course URL slug', 'skillzversity-lms' ); ?>">
								</div>
								<label class="svr-b__label" for="svr-desc"><?php esc_html_e( 'Description', 'skillzversity-lms' ); ?></label>
								<?php
								wp_editor( '', 'svr-desc', array(
									'textarea_name' => 'svr_desc',
									'media_buttons' => true,
									'editor_height' => 200,
									'quicktags'     => true,
								) );
								?>
							</div>

							<?php if ( ! self::can_view_financials() ) : ?>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Pricing', 'skillzversity-lms' ); ?></h3>
								<p class="svr-b__hint"><?php esc_html_e( 'Pricing and payment details are owner-only.', 'skillzversity-lms' ); ?></p>
							</div>
							<?php elseif ( ! $bundle ) : ?>
							<div class="sv-rp__card">
								<div class="svr-b__tabs" role="tablist">
									<button type="button" class="svr-b__tab is-active" data-opt-tab="general"><?php esc_html_e( 'General', 'skillzversity-lms' ); ?></button>
									<button type="button" class="svr-b__tab" data-opt-tab="drip"><?php esc_html_e( 'Content Drip', 'skillzversity-lms' ); ?></button>
									<button type="button" class="svr-b__tab" data-opt-tab="enrollment"><?php esc_html_e( 'Enrollment', 'skillzversity-lms' ); ?></button>
								</div>
								<div data-opt-pane="general">
									<div class="svr-b__field" data-svr-field="level">
										<label class="svr-b__label" for="svr-b-level"><?php esc_html_e( 'Difficulty Level', 'skillzversity-lms' ); ?></label>
										<select class="sv-rp__select" id="svr-b-level">
											<option value="beginner"><?php esc_html_e( 'Beginner', 'skillzversity-lms' ); ?></option>
											<option value="intermediate"><?php esc_html_e( 'Intermediate', 'skillzversity-lms' ); ?></option>
											<option value="advanced"><?php esc_html_e( 'Advanced', 'skillzversity-lms' ); ?></option>
										</select>
									</div>
									<div class="svr-b__field svr-b__field--inline">
										<span><?php esc_html_e( 'Public Course', 'skillzversity-lms' ); ?></span>
										<?php echo SV_Replica_Core::toggle( 'svr_b_public', false, array( 'id' => 'svr-b-public' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- toggle() escapes attrs. ?>
									</div>
									<div class="svr-b__field svr-b__field--inline">
										<span><?php esc_html_e( 'Enable Q&A', 'skillzversity-lms' ); ?></span>
										<?php echo SV_Replica_Core::toggle( 'svr_b_qa', true, array( 'id' => 'svr-b-qa' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									</div>
								</div>
								<div data-opt-pane="drip" hidden>
									<p class="svr-b__hint"><?php esc_html_e( 'Choose how course content unlocks for students.', 'skillzversity-lms' ); ?></p>
									<label class="svr-b__radio"><input type="radio" name="svr-drip" value="date"> <?php esc_html_e( 'Unlock by date', 'skillzversity-lms' ); ?></label>
									<label class="svr-b__radio"><input type="radio" name="svr-drip" value="days"> <?php esc_html_e( 'Unlock after X days', 'skillzversity-lms' ); ?></label>
									<div class="svr-b__field" id="svr-b-drip-days-wrap" hidden>
										<label class="svr-b__label" for="svr-b-drip-days"><?php esc_html_e( 'Days between items', 'skillzversity-lms' ); ?></label>
										<input type="number" class="sv-rp__input" id="svr-b-drip-days" min="0" step="1" value="0">
									</div>
									<label class="svr-b__radio"><input type="radio" name="svr-drip" value="sequential"> <?php esc_html_e( 'Unlock sequentially (complete previous first)', 'skillzversity-lms' ); ?></label>
									<label class="svr-b__radio"><input type="radio" name="svr-drip" value="prerequisites"> <?php esc_html_e( 'Unlock after prerequisites', 'skillzversity-lms' ); ?></label>
									<label class="svr-b__radio"><input type="radio" name="svr-drip" value="none" checked> <?php esc_html_e( 'None — everything available', 'skillzversity-lms' ); ?></label>
								</div>
								<div data-opt-pane="enrollment" hidden>
									<div class="svr-b__field">
										<label class="svr-b__label" for="svr-b-cap"><?php esc_html_e( 'Maximum Students', 'skillzversity-lms' ); ?></label>
										<input type="number" class="sv-rp__input" id="svr-b-cap" min="0" step="1" value="0">
										<span class="svr-b__hint"><?php esc_html_e( '0 = unlimited', 'skillzversity-lms' ); ?></span>
									</div>
									<div class="svr-b__field svr-b__field--inline">
										<span><?php esc_html_e( 'Enrollment Period', 'skillzversity-lms' ); ?></span>
										<?php echo SV_Replica_Core::toggle( 'svr_b_enroll_period', false, array( 'id' => 'svr-b-enroll-period' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									</div>
									<div class="svr-b__field" id="svr-b-enroll-dates" hidden>
										<label class="svr-b__label" for="svr-b-enroll-start"><?php esc_html_e( 'Start date', 'skillzversity-lms' ); ?></label>
										<input type="date" class="sv-rp__input" id="svr-b-enroll-start">
										<label class="svr-b__label" for="svr-b-enroll-end"><?php esc_html_e( 'End date', 'skillzversity-lms' ); ?></label>
										<input type="date" class="sv-rp__input" id="svr-b-enroll-end">
									</div>
									<label class="svr-b__radio"><input type="checkbox" id="svr-b-pause"> <?php esc_html_e( 'Pause Enrollment', 'skillzversity-lms' ); ?></label>
								</div>
							</div>
							<?php else : ?>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Courses in this bundle', 'skillzversity-lms' ); ?></h3>
								<input type="search" class="sv-rp__input" id="svr-bundle-course-search" placeholder="<?php esc_attr_e( 'Search courses…', 'skillzversity-lms' ); ?>">
								<div class="svr-b__scroll-list" id="svr-bundle-course-list"></div>
								<p class="svr-b__hint"><?php esc_html_e( 'Order the selected courses in step 2.', 'skillzversity-lms' ); ?></p>
							</div>
							<?php endif; ?>

							<div class="svr-b__nav">
								<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-basics-save"><?php esc_html_e( 'Save Draft', 'skillzversity-lms' ); ?></button>
								<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-goto-step="curriculum"><?php esc_html_e( 'Next →', 'skillzversity-lms' ); ?></button>
							</div>
						</div>

						<aside class="svr-b__side">
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Visibility', 'skillzversity-lms' ); ?></h3>
								<label class="svr-b__radio"><input type="radio" name="svr-vis" value="public" checked> <?php esc_html_e( 'Public', 'skillzversity-lms' ); ?></label>
								<label class="svr-b__radio"><input type="radio" name="svr-vis" value="password"> <?php esc_html_e( 'Password Protected', 'skillzversity-lms' ); ?></label>
								<div class="svr-b__field" id="svr-b-password-wrap" hidden>
									<input type="text" class="sv-rp__input" id="svr-b-password" placeholder="<?php esc_attr_e( 'Course password', 'skillzversity-lms' ); ?>">
								</div>
								<label class="svr-b__radio"><input type="radio" name="svr-vis" value="private"> <?php esc_html_e( 'Private', 'skillzversity-lms' ); ?></label>
								<p class="svr-b__hint" id="svr-b-updated"></p>
								<div class="svr-b__field svr-b__field--inline">
									<span><?php esc_html_e( 'Schedule', 'skillzversity-lms' ); ?></span>
									<?php echo SV_Replica_Core::toggle( 'svr_b_schedule', false, array( 'id' => 'svr-b-schedule' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</div>
								<div class="svr-b__field" id="svr-b-schedule-wrap" hidden>
									<input type="datetime-local" class="sv-rp__input" id="svr-b-schedule-at">
								</div>
								<div class="svr-b__field svr-b__field--inline">
									<span><?php esc_html_e( 'Spotlight Course', 'skillzversity-lms' ); ?></span>
									<?php echo SV_Replica_Core::toggle( 'svr_b_spotlight', false, array( 'id' => 'svr-b-spotlight' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</div>
							</div>

							<div class="sv-rp__card" data-svr-field="thumbnail">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Featured Image', 'skillzversity-lms' ); ?></h3>
								<div class="svr-b__dropzone" id="svr-b-thumb-drop">
									<img id="svr-b-thumb-img" alt="" hidden>
									<p class="svr-b__hint" id="svr-b-thumb-hint"><?php esc_html_e( 'Upload Thumbnail — JPG, PNG or GIF', 'skillzversity-lms' ); ?></p>
									<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-b-thumb-upload"><?php esc_html_e( 'Upload Thumbnail', 'skillzversity-lms' ); ?></button>
									<span id="svr-b-thumb-actions" hidden>
										<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-b-thumb-replace"><?php esc_html_e( 'Replace', 'skillzversity-lms' ); ?></button>
										<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-b-thumb-remove"><?php esc_html_e( 'Remove', 'skillzversity-lms' ); ?></button>
									</span>
								</div>
								<input type="hidden" id="svr-b-thumb-id" value="0">
							</div>

							<?php if ( ! $bundle ) : ?>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Intro Video', 'skillzversity-lms' ); ?></h3>
								<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-b-intro-add"><?php esc_html_e( 'Add from URL', 'skillzversity-lms' ); ?></button>
								<div class="svr-b__field" id="svr-b-intro-wrap" hidden>
									<input type="url" class="sv-rp__input" id="svr-b-intro-video" placeholder="https://…">
								</div>
							</div>

							<div class="sv-rp__card" data-svr-field="price">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Pricing Model', 'skillzversity-lms' ); ?></h3>
								<label class="svr-b__radio"><input type="radio" name="svr-price-type" value="free" checked> <?php esc_html_e( 'Free', 'skillzversity-lms' ); ?></label>
								<label class="svr-b__radio"><input type="radio" name="svr-price-type" value="paid"> <?php esc_html_e( 'Paid', 'skillzversity-lms' ); ?></label>
								<div class="svr-b__field">
									<label class="svr-b__label" for="svr-b-purchase-option"><?php esc_html_e( 'Purchase Options', 'skillzversity-lms' ); ?></label>
									<select class="sv-rp__select" id="svr-b-purchase-option">
										<option value="one-time"><?php esc_html_e( 'One-time purchase', 'skillzversity-lms' ); ?></option>
										<option value="subscription"><?php esc_html_e( 'Subscription only', 'skillzversity-lms' ); ?></option>
										<option value="subscription-one-time"><?php esc_html_e( 'Subscription & one-time', 'skillzversity-lms' ); ?></option>
										<option value="membership-only"><?php esc_html_e( 'Membership only', 'skillzversity-lms' ); ?></option>
										<option value="all"><?php esc_html_e( 'All options', 'skillzversity-lms' ); ?></option>
									</select>
								</div>
								<div id="svr-b-prices" hidden>
									<div class="svr-b__field">
										<label class="svr-b__label" for="svr-b-regular"><?php esc_html_e( 'Regular Price', 'skillzversity-lms' ); ?></label>
										<input type="number" class="sv-rp__input" id="svr-b-regular" min="0" step="0.01" value="0">
									</div>
									<div class="svr-b__field">
										<label class="svr-b__label" for="svr-b-sale"><?php esc_html_e( 'Sale Price', 'skillzversity-lms' ); ?></label>
										<input type="number" class="sv-rp__input" id="svr-b-sale" min="0" step="0.01" value="">
									</div>
								</div>
							</div>
							<?php else : ?>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Bundle Price', 'skillzversity-lms' ); ?></h3>
								<input type="number" class="sv-rp__input" id="svr-bundle-price" min="0" step="0.01" value="0">
							</div>
							<?php endif; ?>

							<div class="sv-rp__card" data-svr-field="category">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Categories', 'skillzversity-lms' ); ?></h3>
								<input type="search" class="sv-rp__input" id="svr-cat-search" placeholder="<?php esc_attr_e( 'Search categories…', 'skillzversity-lms' ); ?>">
								<div class="svr-b__scroll-list" id="svr-cat-tree"><?php self::render_category_tree(); ?></div>
								<div class="svr-b__inline-add">
									<input type="text" class="sv-rp__input" id="svr-cat-new" placeholder="<?php esc_attr_e( 'New category name', 'skillzversity-lms' ); ?>">
									<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-cat-add"><?php esc_html_e( 'Add', 'skillzversity-lms' ); ?></button>
								</div>
							</div>

							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Tags', 'skillzversity-lms' ); ?></h3>
								<div class="svr-b__tokens" id="svr-tag-box">
									<input type="text" id="svr-tag-input" placeholder="<?php esc_attr_e( 'Type and press Enter…', 'skillzversity-lms' ); ?>">
								</div>
							</div>

							<?php if ( $is_admin ) : ?>
							<div class="sv-rp__card" data-svr-field="instructor">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Author', 'skillzversity-lms' ); ?></h3>
								<select class="sv-rp__select" id="svr-b-author">
									<?php
									foreach ( get_users( array( 'capability' => 'sv_manage_courses', 'number' => 100 ) ) as $user ) {
										echo '<option value="' . (int) $user->ID . '">' . esc_html( $user->display_name ) . '</option>';
									}
									?>
								</select>
							</div>
							<?php endif; ?>

							<?php if ( ! $bundle ) : ?>
							<div class="sv-rp__card" data-svr-field="instructor">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Instructors', 'skillzversity-lms' ); ?></h3>
								<input type="search" class="sv-rp__input" id="svr-inst-search" placeholder="<?php esc_attr_e( 'Search instructors…', 'skillzversity-lms' ); ?>">
								<div class="svr-b__picker-results" id="svr-inst-results"></div>
								<div class="svr-b__picker-selected" id="svr-inst-selected"></div>
							</div>
							<?php endif; ?>
						</aside>
					</div>
				</section>

				<!-- ============ CURRICULUM ============ -->
				<section class="svr-b__panel" data-step-panel="curriculum" hidden>
					<div class="svr-b__curriculum-head">
						<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-goto-step="basics">← <?php esc_html_e( 'Back', 'skillzversity-lms' ); ?></button>
						<h2><?php echo esc_html( $bundle ? __( 'Selected Courses', 'skillzversity-lms' ) : __( 'Curriculum', 'skillzversity-lms' ) ); ?></h2>
						<?php if ( ! $bundle ) : ?>
						<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-expand-all"><?php esc_html_e( 'Expand All', 'skillzversity-lms' ); ?></button>
						<?php endif; ?>
					</div>
					<?php if ( ! $bundle ) : ?>
					<div id="svr-curriculum" data-svr-field="curriculum"></div>
					<button type="button" class="svr-b__add-topic" id="svr-add-topic">+ <?php esc_html_e( 'Add Topic', 'skillzversity-lms' ); ?></button>
					<?php else : ?>
					<div id="svr-bundle-selected"></div>
					<p class="svr-b__hint"><?php esc_html_e( 'Drag to reorder. Add or remove courses in step 1.', 'skillzversity-lms' ); ?></p>
					<?php endif; ?>
					<div class="svr-b__nav">
						<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-goto-step="basics">← <?php esc_html_e( 'Back', 'skillzversity-lms' ); ?></button>
						<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-goto-step="additional"><?php esc_html_e( 'Next →', 'skillzversity-lms' ); ?></button>
					</div>
				</section>

				<!-- ============ ADDITIONAL ============ -->
				<section class="svr-b__panel" data-step-panel="additional" hidden>
					<div class="svr-b__layout">
						<div class="svr-b__main">
							<?php if ( ! $bundle ) : ?>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Course Overview', 'skillzversity-lms' ); ?></h3>
								<div class="svr-b__field" data-svr-field="what_you_learn">
									<label class="svr-b__label" for="svr-a-outcomes"><?php esc_html_e( 'What Will I Learn?', 'skillzversity-lms' ); ?></label>
									<textarea class="sv-rp__input" id="svr-a-outcomes" rows="4" placeholder="<?php esc_attr_e( 'One outcome per line…', 'skillzversity-lms' ); ?>"></textarea>
								</div>
								<div class="svr-b__field">
									<label class="svr-b__label" for="svr-a-audience"><?php esc_html_e( 'Target Audience', 'skillzversity-lms' ); ?></label>
									<textarea class="sv-rp__input" id="svr-a-audience" rows="3"></textarea>
								</div>
								<div class="svr-b__field">
									<span class="svr-b__label"><?php esc_html_e( 'Total Duration', 'skillzversity-lms' ); ?></span>
									<span class="svr-b__duration">
										<input type="number" class="sv-rp__input" id="svr-a-dur-h" min="0" value="0"> <?php esc_html_e( 'h', 'skillzversity-lms' ); ?>
										<input type="number" class="sv-rp__input" id="svr-a-dur-m" min="0" max="59" value="0"> <?php esc_html_e( 'm', 'skillzversity-lms' ); ?>
									</span>
								</div>
								<div class="svr-b__field">
									<label class="svr-b__label" for="svr-a-materials"><?php esc_html_e( 'Materials Included', 'skillzversity-lms' ); ?></label>
									<textarea class="sv-rp__input" id="svr-a-materials" rows="3"></textarea>
								</div>
								<div class="svr-b__field" data-svr-field="requirements">
									<label class="svr-b__label" for="svr-a-requirements"><?php esc_html_e( 'Requirements', 'skillzversity-lms' ); ?></label>
									<textarea class="sv-rp__input" id="svr-a-requirements" rows="3"></textarea>
								</div>
							</div>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Certificate', 'skillzversity-lms' ); ?></h3>
								<div class="svr-b__cert-grid" id="svr-cert-grid">
									<button type="button" class="svr-b__cert" data-cert="none"><?php esc_html_e( 'None', 'skillzversity-lms' ); ?></button>
									<button type="button" class="svr-b__cert is-selected" data-cert=""><?php esc_html_e( 'Default', 'skillzversity-lms' ); ?></button>
									<?php
									if ( class_exists( 'SV_Settings_Cert' ) ) {
										foreach ( SV_Settings_Cert::templates() as $key => $tpl ) {
											echo '<button type="button" class="svr-b__cert" data-cert="' . esc_attr( $key ) . '">' . esc_html( $tpl['label'] ) . '<span>' . esc_html( $tpl['desc'] ) . '</span></button>';
										}
									}
									?>
								</div>
							</div>
							<?php else : ?>
							<div class="sv-rp__card">
								<p><?php esc_html_e( 'Bundles use the Basics and Courses steps. Publish from the top bar when ready.', 'skillzversity-lms' ); ?></p>
							</div>
							<?php endif; ?>
							<div class="svr-b__nav">
								<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-goto-step="curriculum">← <?php esc_html_e( 'Back', 'skillzversity-lms' ); ?></button>
								<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-additional-save"><?php esc_html_e( 'Save', 'skillzversity-lms' ); ?></button>
							</div>
						</div>
						<?php if ( ! $bundle ) : ?>
						<aside class="svr-b__side">
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Prerequisites', 'skillzversity-lms' ); ?></h3>
								<input type="search" class="sv-rp__input" id="svr-pre-search" placeholder="<?php esc_attr_e( 'Search courses…', 'skillzversity-lms' ); ?>">
								<div class="svr-b__picker-results" id="svr-pre-results"></div>
								<div class="svr-b__picker-selected" id="svr-pre-selected"></div>
							</div>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Attachments', 'skillzversity-lms' ); ?></h3>
								<div id="svr-attachments"></div>
								<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-attach-add"><?php esc_html_e( 'Add Attachment', 'skillzversity-lms' ); ?></button>
							</div>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Google Classroom', 'skillzversity-lms' ); ?></h3>
								<label class="svr-b__label" for="svr-a-classroom"><?php esc_html_e( 'Classroom URL', 'skillzversity-lms' ); ?></label>
								<input type="url" class="sv-rp__input" id="svr-a-classroom" placeholder="https://classroom.google.com/…">
							</div>
							<div class="sv-rp__card">
								<h3 class="svr-b__card-title"><?php esc_html_e( 'Schedule Live Class', 'skillzversity-lms' ); ?></h3>
								<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-live-zoom"><?php esc_html_e( 'Create Zoom Meeting', 'skillzversity-lms' ); ?></button>
								<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-live-meet"><?php esc_html_e( 'Create Google Meet Link', 'skillzversity-lms' ); ?></button>
							</div>
						</aside>
						<?php endif; ?>
					</div>
				</section>
			</div>

			<?php self::render_modals(); ?>
			<?php SV_Replica_Core::confirm_modal(); ?>
			<div class="sv-rp__toasts" aria-live="polite"></div>
		</div>
		<?php
	}

	/** Category checkbox tree (hierarchical, indented). */
	private static function render_category_tree() {
		$terms = get_terms( array( 'taxonomy' => 'sv_course_category', 'hide_empty' => false, 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			echo '<p class="svr-b__hint">' . esc_html__( 'No categories yet.', 'skillzversity-lms' ) . '</p>';
			return;
		}
		$by_parent = array();
		foreach ( $terms as $term ) {
			$by_parent[ (int) $term->parent ][] = $term;
		}
		$walk = function ( $parent, $depth ) use ( &$walk, $by_parent ) {
			foreach ( $by_parent[ $parent ] ?? array() as $term ) {
				echo '<label class="svr-b__cat" data-name="' . esc_attr( mb_strtolower( $term->name ) ) . '" style="padding-left:' . (int) ( 6 + $depth * 16 ) . 'px"><input type="checkbox" name="svr-cat" value="' . (int) $term->term_id . '"> ' . esc_html( $term->name ) . '</label>';
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
	}

	/** Lesson / quiz / assignment / live / AI modals for the builder. */
	private static function render_modals() {
		?>
		<input type="file" id="svr-import-file" accept=".json,application/json" hidden>

		<!-- Lesson editor -->
		<div class="svr-b__modal-backdrop" id="svr-lesson-modal" hidden>
			<div class="svr-b__modal svr-b__modal--full" role="dialog" aria-modal="true">
				<div class="svr-b__modal-head">
					<h3><?php esc_html_e( 'Lesson', 'skillzversity-lms' ); ?> <span class="svr-b__modal-sub">| <?php esc_html_e( 'Topic:', 'skillzversity-lms' ); ?> <span id="svr-lesson-topic"></span></span></h3>
					<button type="button" class="svr-b__modal-close" data-close-modal="svr-lesson-modal">✕</button>
				</div>
				<div class="svr-b__modal-body svr-b__modal-body--split">
					<div class="svr-b__modal-main">
						<label class="svr-b__label" for="svr-l-title"><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></label>
						<div class="svr-b__title-row">
							<input type="text" class="sv-rp__input" id="svr-l-title">
							<button type="button" class="sv-rp__btn sv-rp__btn--outline" id="svr-l-title-ai" title="<?php esc_attr_e( 'Generate title ideas with AI', 'skillzversity-lms' ); ?>">✦</button>
						</div>
						<label class="svr-b__label" for="svr-lesson-content"><?php esc_html_e( 'Content', 'skillzversity-lms' ); ?></label>
						<?php
						wp_editor( '', 'svr-lesson-content', array(
							'textarea_name' => 'svr_lesson_content',
							'media_buttons' => true,
							'editor_height' => 260,
							'quicktags'     => true,
						) );
						?>
					</div>
					<aside class="svr-b__modal-side">
						<div class="sv-rp__card">
							<h4><?php esc_html_e( 'Featured Image', 'skillzversity-lms' ); ?></h4>
							<img id="svr-l-thumb-img" alt="" hidden>
							<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-l-thumb-btn"><?php esc_html_e( 'Set Image', 'skillzversity-lms' ); ?></button>
							<input type="hidden" id="svr-l-thumb-id" value="0">
						</div>
						<div class="sv-rp__card" data-svr-field="lesson_video">
							<h4><?php esc_html_e( 'Video', 'skillzversity-lms' ); ?></h4>
							<input type="url" class="sv-rp__input" id="svr-l-video" placeholder="<?php esc_attr_e( 'YouTube, Vimeo or MP4 URL…', 'skillzversity-lms' ); ?>">
							<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-l-video-check"><?php esc_html_e( 'Check Video', 'skillzversity-lms' ); ?></button>
							<div id="svr-l-video-info" hidden>
								<img id="svr-l-video-thumb" alt="">
								<p class="svr-b__hint"><span id="svr-l-video-source"></span> · <span id="svr-l-video-duration"></span></p>
								<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-l-video-thumb-replace"><?php esc_html_e( 'Replace Thumbnail', 'skillzversity-lms' ); ?></button>
							</div>
							<span class="svr-b__label"><?php esc_html_e( 'Video Playback Time', 'skillzversity-lms' ); ?></span>
							<span class="svr-b__duration">
								<input type="number" class="sv-rp__input" id="svr-l-dur-h" min="0" value="0"> h
								<input type="number" class="sv-rp__input" id="svr-l-dur-m" min="0" max="59" value="0"> m
								<input type="number" class="sv-rp__input" id="svr-l-dur-s" min="0" max="59" value="0"> s
							</span>
						</div>
						<div class="sv-rp__card" data-svr-field="lesson_attach">
							<h4><?php esc_html_e( 'Exercise Files', 'skillzversity-lms' ); ?></h4>
							<div id="svr-l-files"></div>
							<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-l-files-add"><?php esc_html_e( 'Upload Files', 'skillzversity-lms' ); ?></button>
						</div>
						<div class="sv-rp__card">
							<div class="svr-b__field svr-b__field--inline">
								<span><?php esc_html_e( 'Lesson Preview', 'skillzversity-lms' ); ?></span>
								<?php echo SV_Replica_Core::toggle( 'svr_l_preview', false, array( 'id' => 'svr-l-preview' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
							<label class="svr-b__label" for="svr-l-drip-type"><?php esc_html_e( 'Content Drip', 'skillzversity-lms' ); ?></label>
							<select class="sv-rp__select" id="svr-l-drip-type">
								<option value=""><?php esc_html_e( 'Inherit course default', 'skillzversity-lms' ); ?></option>
								<option value="none"><?php esc_html_e( 'Available immediately', 'skillzversity-lms' ); ?></option>
								<option value="days"><?php esc_html_e( 'After X days', 'skillzversity-lms' ); ?></option>
								<option value="date"><?php esc_html_e( 'On a date', 'skillzversity-lms' ); ?></option>
							</select>
							<input type="number" class="sv-rp__input" id="svr-l-drip-days" min="0" value="0" hidden>
							<input type="datetime-local" class="sv-rp__input" id="svr-l-drip-date" hidden>
						</div>
					</aside>
				</div>
				<div class="svr-b__modal-foot">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-close-modal="svr-lesson-modal"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-lesson-save"><?php esc_html_e( 'Save Lesson', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>

		<!-- Quiz editor -->
		<div class="svr-b__modal-backdrop" id="svr-quiz-modal" hidden>
			<div class="svr-b__modal svr-b__modal--full" role="dialog" aria-modal="true">
				<div class="svr-b__modal-head">
					<div class="svr-b__tabs">
						<button type="button" class="svr-b__tab is-active" data-quiz-tab="questions"><?php esc_html_e( 'Question Details', 'skillzversity-lms' ); ?></button>
						<button type="button" class="svr-b__tab" data-quiz-tab="settings"><?php esc_html_e( 'Settings', 'skillzversity-lms' ); ?></button>
					</div>
					<button type="button" class="svr-b__modal-close" data-close-modal="svr-quiz-modal">✕</button>
				</div>
				<div class="svr-b__modal-body" data-quiz-pane="questions">
					<div class="svr-qz">
						<div class="svr-qz__left">
							<input type="text" class="sv-rp__input" id="svr-qz-title" placeholder="<?php esc_attr_e( 'Quiz title…', 'skillzversity-lms' ); ?>">
							<ul class="svr-qz__list" id="svr-qz-list"></ul>
							<button type="button" class="svr-qz__add" id="svr-qz-add">+</button>
							<div class="svr-qz__types" id="svr-qz-type-picker" hidden>
								<?php foreach ( SV_Replica_Quiz::types() as $key => $label ) : ?>
								<button type="button" data-qtype="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></button>
								<?php endforeach; ?>
							</div>
						</div>
						<div class="svr-qz__centre" id="svr-qz-editor"></div>
						<aside class="svr-qz__right" id="svr-qz-side"></aside>
					</div>
				</div>
				<div class="svr-b__modal-body" data-quiz-pane="settings" hidden>
					<div class="svr-b__settings-grid">
						<div class="svr-b__field">
							<span class="svr-b__label"><?php esc_html_e( 'Time Limit', 'skillzversity-lms' ); ?></span>
							<span class="svr-b__duration">
								<input type="number" class="sv-rp__input" id="svr-qs-time-value" min="0" step="1" value="0">
								<select class="sv-rp__select" id="svr-qs-time-unit">
									<option value="seconds"><?php esc_html_e( 'Seconds', 'skillzversity-lms' ); ?></option>
									<option value="minutes" selected><?php esc_html_e( 'Minutes', 'skillzversity-lms' ); ?></option>
									<option value="hours"><?php esc_html_e( 'Hours', 'skillzversity-lms' ); ?></option>
								</select>
							</span>
						</div>
						<div class="svr-b__field svr-b__field--inline"><span><?php esc_html_e( 'Hide Quiz Time', 'skillzversity-lms' ); ?></span><?php echo SV_Replica_Core::toggle( 'svr_qs_hide_time', false, array( 'id' => 'svr-qs-hide-time' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
						<div class="svr-b__field">
							<label class="svr-b__label" for="svr-qs-feedback"><?php esc_html_e( 'Feedback Mode', 'skillzversity-lms' ); ?></label>
							<select class="sv-rp__select" id="svr-qs-feedback">
								<option value="default"><?php esc_html_e( 'Default', 'skillzversity-lms' ); ?></option>
								<option value="reveal"><?php esc_html_e( 'Reveal correct answers', 'skillzversity-lms' ); ?></option>
								<option value="retry"><?php esc_html_e( 'Retry mode', 'skillzversity-lms' ); ?></option>
							</select>
						</div>
						<div class="svr-b__field"><label class="svr-b__label" for="svr-qs-attempts"><?php esc_html_e( 'Attempts Allowed (0 = unlimited)', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-qs-attempts" min="0" value="0"></div>
						<div class="svr-b__field"><label class="svr-b__label" for="svr-qs-passing"><?php esc_html_e( 'Passing Grade (%)', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-qs-passing" min="1" max="100" value="70"></div>
						<div class="svr-b__field"><label class="svr-b__label" for="svr-qs-maxq"><?php esc_html_e( 'Max Questions to Answer (0 = all)', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-qs-maxq" min="0" value="0"></div>
						<h4 class="svr-b__settings-sub"><?php esc_html_e( 'Advanced Settings', 'skillzversity-lms' ); ?></h4>
						<div class="svr-b__field svr-b__field--inline"><span><?php esc_html_e( 'Auto Start Quiz', 'skillzversity-lms' ); ?></span><?php echo SV_Replica_Core::toggle( 'svr_qs_auto_start', false, array( 'id' => 'svr-qs-auto-start' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
						<div class="svr-b__field">
							<label class="svr-b__label" for="svr-qs-layout"><?php esc_html_e( 'Question Layout', 'skillzversity-lms' ); ?></label>
							<select class="sv-rp__select" id="svr-qs-layout">
								<option value=""><?php esc_html_e( 'Site default', 'skillzversity-lms' ); ?></option>
								<option value="single"><?php esc_html_e( 'Single page', 'skillzversity-lms' ); ?></option>
								<option value="stepped"><?php esc_html_e( 'One question at a time', 'skillzversity-lms' ); ?></option>
							</select>
						</div>
						<div class="svr-b__field">
							<label class="svr-b__label" for="svr-qs-order"><?php esc_html_e( 'Question Order', 'skillzversity-lms' ); ?></label>
							<select class="sv-rp__select" id="svr-qs-order">
								<option value="sequential"><?php esc_html_e( 'Sequential', 'skillzversity-lms' ); ?></option>
								<option value="random"><?php esc_html_e( 'Random', 'skillzversity-lms' ); ?></option>
							</select>
						</div>
						<div class="svr-b__field svr-b__field--inline"><span><?php esc_html_e( 'Hide Question Number', 'skillzversity-lms' ); ?></span><?php echo SV_Replica_Core::toggle( 'svr_qs_hide_number', false, array( 'id' => 'svr-qs-hide-number' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
						<div class="svr-b__field"><label class="svr-b__label" for="svr-qs-short-limit"><?php esc_html_e( 'Short Answer Character Limit', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-qs-short-limit" min="0" value="200"></div>
						<div class="svr-b__field"><label class="svr-b__label" for="svr-qs-essay-limit"><?php esc_html_e( 'Essay Character Limit', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-qs-essay-limit" min="0" value="500"></div>
					</div>
				</div>
				<div class="svr-b__modal-foot">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-close-modal="svr-quiz-modal"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-quiz-save"><?php esc_html_e( 'Save Quiz', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>

		<!-- Assignment editor -->
		<div class="svr-b__modal-backdrop" id="svr-assignment-modal" hidden>
			<div class="svr-b__modal svr-b__modal--full" role="dialog" aria-modal="true">
				<div class="svr-b__modal-head">
					<h3><?php esc_html_e( 'Assignment', 'skillzversity-lms' ); ?></h3>
					<button type="button" class="svr-b__modal-close" data-close-modal="svr-assignment-modal">✕</button>
				</div>
				<div class="svr-b__modal-body svr-b__modal-body--split">
					<div class="svr-b__modal-main">
						<label class="svr-b__label" for="svr-as-title"><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></label>
						<input type="text" class="sv-rp__input" id="svr-as-title">
						<label class="svr-b__label" for="svr-assign-content"><?php esc_html_e( 'Content', 'skillzversity-lms' ); ?></label>
						<?php
						wp_editor( '', 'svr-assign-content', array(
							'textarea_name' => 'svr_assign_content',
							'media_buttons' => true,
							'editor_height' => 260,
							'quicktags'     => true,
						) );
						?>
					</div>
					<aside class="svr-b__modal-side">
						<div class="sv-rp__card">
							<h4><?php esc_html_e( 'Attachments', 'skillzversity-lms' ); ?></h4>
							<div id="svr-as-attachments"></div>
							<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-as-attach-add"><?php esc_html_e( 'Add Attachment', 'skillzversity-lms' ); ?></button>
						</div>
						<div class="sv-rp__card">
							<span class="svr-b__label"><?php esc_html_e( 'Time Limit', 'skillzversity-lms' ); ?></span>
							<span class="svr-b__duration">
								<input type="number" class="sv-rp__input" id="svr-as-time-value" min="0" value="0">
								<select class="sv-rp__select" id="svr-as-time-unit">
									<option value="hours"><?php esc_html_e( 'Hours', 'skillzversity-lms' ); ?></option>
									<option value="days" selected><?php esc_html_e( 'Days', 'skillzversity-lms' ); ?></option>
									<option value="weeks"><?php esc_html_e( 'Weeks', 'skillzversity-lms' ); ?></option>
								</select>
							</span>
							<div class="svr-b__field svr-b__field--inline"><span><?php esc_html_e( 'Deadline From Start', 'skillzversity-lms' ); ?></span><?php echo SV_Replica_Core::toggle( 'svr_as_deadline_start', false, array( 'id' => 'svr-as-deadline-start' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
							<div class="svr-b__field"><label class="svr-b__label" for="svr-as-total"><?php esc_html_e( 'Total Points', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-as-total" min="1" value="100"></div>
							<div class="svr-b__field"><label class="svr-b__label" for="svr-as-minpass"><?php esc_html_e( 'Minimum Pass Points', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-as-minpass" min="0" value="50"></div>
							<div class="svr-b__field"><label class="svr-b__label" for="svr-as-file-limit"><?php esc_html_e( 'File Upload Limit', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-as-file-limit" min="1" value="1"></div>
							<div class="svr-b__field"><label class="svr-b__label" for="svr-as-max-mb"><?php esc_html_e( 'Max File Size (MB)', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-as-max-mb" min="1" value="10"></div>
							<div class="svr-b__field svr-b__field--inline"><span><?php esc_html_e( 'Allow Resubmission', 'skillzversity-lms' ); ?></span><?php echo SV_Replica_Core::toggle( 'svr_as_resubmit', false, array( 'id' => 'svr-as-resubmit' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
							<div class="svr-b__field" id="svr-as-attempts-wrap" hidden><label class="svr-b__label" for="svr-as-max-attempts"><?php esc_html_e( 'Max Attempts', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-as-max-attempts" min="1" value="3"></div>
						</div>
					</aside>
				</div>
				<div class="svr-b__modal-foot">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-close-modal="svr-assignment-modal"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-assignment-save"><?php esc_html_e( 'Save Assignment', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>

		<!-- Live lesson editor -->
		<div class="svr-b__modal-backdrop" id="svr-live-modal" hidden>
			<div class="svr-b__modal" role="dialog" aria-modal="true">
				<div class="svr-b__modal-head">
					<h3><?php esc_html_e( 'Live Lesson', 'skillzversity-lms' ); ?></h3>
					<button type="button" class="svr-b__modal-close" data-close-modal="svr-live-modal">✕</button>
				</div>
				<div class="svr-b__modal-body">
					<div class="svr-b__field"><label class="svr-b__label" for="svr-lv-title"><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></label><input type="text" class="sv-rp__input" id="svr-lv-title"></div>
					<div class="svr-b__field">
						<label class="svr-b__label" for="svr-lv-platform"><?php esc_html_e( 'Platform', 'skillzversity-lms' ); ?></label>
						<select class="sv-rp__select" id="svr-lv-platform">
							<option value="meet"><?php esc_html_e( 'Google Meet', 'skillzversity-lms' ); ?></option>
							<option value="zoom"><?php esc_html_e( 'Zoom', 'skillzversity-lms' ); ?></option>
							<option value="other"><?php esc_html_e( 'Other', 'skillzversity-lms' ); ?></option>
						</select>
					</div>
					<div class="svr-b__field"><label class="svr-b__label" for="svr-lv-starts"><?php esc_html_e( 'Starts At', 'skillzversity-lms' ); ?></label><input type="datetime-local" class="sv-rp__input" id="svr-lv-starts"></div>
					<div class="svr-b__field"><label class="svr-b__label" for="svr-lv-duration"><?php esc_html_e( 'Duration (minutes)', 'skillzversity-lms' ); ?></label><input type="number" class="sv-rp__input" id="svr-lv-duration" min="5" value="60"></div>
					<div class="svr-b__field">
						<label class="svr-b__label" for="svr-lv-join"><?php esc_html_e( 'Join URL', 'skillzversity-lms' ); ?></label>
						<input type="url" class="sv-rp__input" id="svr-lv-join" placeholder="https://…">
						<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-lv-create-meeting"><?php esc_html_e( 'Create Meeting', 'skillzversity-lms' ); ?></button>
						<p class="svr-b__hint" id="svr-lv-note"></p>
					</div>
					<div class="svr-b__field"><label class="svr-b__label" for="svr-lv-desc"><?php esc_html_e( 'Description', 'skillzversity-lms' ); ?></label><textarea class="sv-rp__input" id="svr-lv-desc" rows="3"></textarea></div>
				</div>
				<div class="svr-b__modal-foot">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-close-modal="svr-live-modal"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-live-save"><?php esc_html_e( 'Save Live Lesson', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>

		<!-- AI panel -->
		<div class="svr-b__modal-backdrop" id="svr-ai-panel" hidden>
			<div class="svr-b__modal" role="dialog" aria-modal="true">
				<div class="svr-b__modal-head">
					<h3>✦ <?php esc_html_e( 'Generate with AI', 'skillzversity-lms' ); ?></h3>
					<button type="button" class="svr-b__modal-close" data-close-modal="svr-ai-panel">✕</button>
				</div>
				<div class="svr-b__modal-body">
					<div class="svr-b__field">
						<label class="svr-b__label" for="svr-ai-mode"><?php esc_html_e( 'Generate', 'skillzversity-lms' ); ?></label>
						<select class="sv-rp__select" id="svr-ai-mode">
							<option value="titles"><?php esc_html_e( 'Title ideas', 'skillzversity-lms' ); ?></option>
							<option value="description"><?php esc_html_e( 'Course description', 'skillzversity-lms' ); ?></option>
							<option value="outline"><?php esc_html_e( 'Full outline (topics & lessons)', 'skillzversity-lms' ); ?></option>
						</select>
					</div>
					<div class="svr-b__field"><label class="svr-b__label" for="svr-ai-topic"><?php esc_html_e( 'Topic', 'skillzversity-lms' ); ?></label><input type="text" class="sv-rp__input" id="svr-ai-topic" placeholder="<?php esc_attr_e( 'e.g. Excel for beginners', 'skillzversity-lms' ); ?>"></div>
					<div class="svr-b__field">
						<label class="svr-b__label" for="svr-ai-level"><?php esc_html_e( 'Level', 'skillzversity-lms' ); ?></label>
						<select class="sv-rp__select" id="svr-ai-level">
							<option value="beginner"><?php esc_html_e( 'Beginner', 'skillzversity-lms' ); ?></option>
							<option value="intermediate"><?php esc_html_e( 'Intermediate', 'skillzversity-lms' ); ?></option>
							<option value="advanced"><?php esc_html_e( 'Advanced', 'skillzversity-lms' ); ?></option>
						</select>
					</div>
					<div id="svr-ai-results"></div>
				</div>
				<div class="svr-b__modal-foot">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-close-modal="svr-ai-panel"><?php esc_html_e( 'Close', 'skillzversity-lms' ); ?></button>
					<button type="button" class="svr-b__ai-btn" id="svr-ai-generate"><?php esc_html_e( 'Generate', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Builder payload
	// ---------------------------------------------------------------------

	/** Enriched curriculum item summary for the builder. */
	private static function item_summary( $item ) {
		$post = get_post( $item['id'] );
		$out  = array(
			'type'  => $item['type'],
			'id'    => (int) $item['id'],
			'title' => $post ? $post->post_title : __( '(deleted)', 'skillzversity-lms' ),
		);
		if ( 'quiz' === $item['type'] ) {
			$out['questions'] = count( SV_CPT::get_questions( $item['id'] ) );
		} elseif ( 'assignment' === $item['type'] ) {
			$out['points'] = (int) get_post_meta( $item['id'], '_sv_assignment_total_points', true );
		} elseif ( 'live' === $item['type'] ) {
			$out['platform']  = (string) get_post_meta( $item['id'], '_sv_live_platform', true );
			$out['starts_at'] = (string) get_post_meta( $item['id'], '_sv_live_starts_at', true );
		} else {
			$out['duration'] = (int) get_post_meta( $item['id'], '_sv_duration', true );
			$out['preview']  = (int) get_post_meta( $item['id'], '_sv_is_preview', true );
		}
		return $out;
	}

	private static function enriched_curriculum( $course_id ) {
		$out = array();
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			$items = array();
			foreach ( $topic['items'] as $item ) {
				$items[] = self::item_summary( $item );
			}
			$out[] = array( 'id' => $topic['id'], 'title' => $topic['title'], 'summary' => $topic['summary'], 'items' => $items );
		}
		return $out;
	}

	private static function course_payload( $post ) {
		$id = $post->ID;
		$product_id = SV_Enrollment::product_id( $id );
		$regular = (float) get_post_meta( $id, '_sv_regular_price', true );
		$sale    = get_post_meta( $id, '_sv_sale_price', true );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$regular = (float) $product->get_regular_price();
				$sale    = $product->get_sale_price();
			}
		}
		$thumb_id = (int) get_post_thumbnail_id( $id );
		$attachments = array();
		foreach ( array_map( 'absint', (array) get_post_meta( $id, '_sv_attachments', true ) ) as $att_id ) {
			if ( $att_id ) {
				$attachments[] = array( 'id' => $att_id, 'title' => get_the_title( $att_id ), 'url' => wp_get_attachment_url( $att_id ) );
			}
		}
		$schedule = (string) get_post_meta( $id, '_sv_schedule_at', true );
		return array(
			'id'              => (int) $id,
			'title'           => $post->post_title,
			'slug'            => $post->post_name,
			'content'         => $post->post_content,
			'status'          => $post->post_status,
			'visibility'      => (string) ( get_post_meta( $id, '_sv_visibility', true ) ?: ( $post->post_password ? 'password' : ( 'private' === $post->post_status ? 'private' : 'public' ) ) ),
			'password'        => (string) $post->post_password,
			'schedule_enabled' => $schedule ? 1 : 0,
			'schedule_at'     => $schedule ? str_replace( ' ', 'T', substr( $schedule, 0, 16 ) ) : '',
			'modified'        => SV_Replica_Core::date_fmt( $post->post_modified ),
			'thumbnail_id'    => $thumb_id,
			'thumbnail_url'   => $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'medium' ) : '',
			'intro_video'     => (string) ( get_post_meta( $id, '_sv_intro_video_url', true ) ?: get_post_meta( $id, '_sv_preview_video', true ) ),
			'level'           => (string) ( get_post_meta( $id, '_sv_level', true ) ?: 'beginner' ),
			'public_course'   => (int) get_post_meta( $id, '_sv_public_course', true ),
			'qa_enabled'      => '0' === (string) get_post_meta( $id, '_sv_qa_enabled', true ) ? 0 : 1,
			'drip_mode'       => (string) ( get_post_meta( $id, '_sv_drip_mode', true ) ?: 'none' ),
			'drip_days'       => (int) get_post_meta( $id, '_sv_p2_drip_interval_days', true ),
			'enrollment_cap'  => (int) get_post_meta( $id, '_sv_enrollment_cap', true ),
			'enroll_period'   => (int) get_post_meta( $id, '_sv_enroll_period_enabled', true ),
			'enroll_start'    => (string) get_post_meta( $id, '_sv_enroll_start', true ),
			'enroll_end'      => (string) get_post_meta( $id, '_sv_enroll_end', true ),
			'pause_enrollment' => (int) get_post_meta( $id, '_sv_pause_enrollment', true ),
			'price_type'      => SV_Enrollment::price_type( $id ),
			'purchase_option' => (string) ( get_post_meta( $id, '_sv_purchase_option', true ) ?: 'one-time' ),
			'regular_price'   => self::can_view_financials() ? $regular : 0,
			'sale_price'      => self::can_view_financials() ? ( '' === $sale ? '' : (float) $sale ) : '',
			'price_hidden'    => self::can_view_financials() ? 0 : 1,
			'categories'      => array_map( 'intval', wp_get_object_terms( $id, 'sv_course_category', array( 'fields' => 'ids' ) ) ),
			'tags'            => array_values( wp_get_object_terms( $id, 'sv_course_tag', array( 'fields' => 'names' ) ) ),
			'author_id'       => (int) $post->post_author,
			'instructors'     => array_map( 'absint', (array) get_post_meta( $id, '_sv_instructors', true ) ),
			'learning_outcomes' => (string) ( get_post_meta( $id, '_sv_learning_outcomes', true ) ?: get_post_meta( $id, '_sv_what_you_learn', true ) ),
			'target_audience' => (string) get_post_meta( $id, '_sv_target_audience', true ),
			'duration_h'      => '' !== (string) get_post_meta( $id, '_sv_duration_hours', true ) ? (int) get_post_meta( $id, '_sv_duration_hours', true ) : (int) floor( (int) get_post_meta( $id, '_sv_duration', true ) / 60 ),
			'duration_m'      => '' !== (string) get_post_meta( $id, '_sv_duration_minutes', true ) ? (int) get_post_meta( $id, '_sv_duration_minutes', true ) : (int) get_post_meta( $id, '_sv_duration', true ) % 60,
			'materials'       => (string) ( get_post_meta( $id, '_sv_materials_included', true ) ?: get_post_meta( $id, '_sv_materials', true ) ),
			'classroom_url'   => (string) get_post_meta( $id, '_sv_classroom_url', true ),
			'spotlight'       => (int) get_post_meta( $id, '_sv_spotlight', true ),
			'requirements'    => (string) get_post_meta( $id, '_sv_requirements', true ),
			'certificate_template' => (string) get_post_meta( $id, '_sv_certificate_template', true ),
			'prerequisites'   => array_map( 'absint', (array) get_post_meta( $id, '_sv_prerequisites', true ) ),
			'attachments'     => $attachments,
			'permalink'       => get_permalink( $id ),
			'preview_url'     => get_preview_post_link( $id ),
		);
	}

	private static function bundle_payload( $post ) {
		$thumb_id = (int) get_post_thumbnail_id( $post->ID );
		return array(
			'id'            => (int) $post->ID,
			'title'         => $post->post_title,
			'slug'          => $post->post_name,
			'content'       => $post->post_content,
			'status'        => $post->post_status,
			'price'         => self::can_view_financials() ? (float) get_post_meta( $post->ID, '_sv_bundle_price', true ) : 0,
			'price_hidden'  => self::can_view_financials() ? 0 : 1,
			'course_ids'    => SV_P2_Commerce::bundle_courses( $post->ID ),
			'thumbnail_id'  => $thumb_id,
			'thumbnail_url' => $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'medium' ) : '',
			'categories'    => array_map( 'intval', wp_get_object_terms( $post->ID, 'sv_course_category', array( 'fields' => 'ids' ) ) ),
			'tags'          => array_values( wp_get_object_terms( $post->ID, 'sv_course_tag', array( 'fields' => 'names' ) ) ),
			'author_id'     => (int) $post->post_author,
			'modified'      => SV_Replica_Core::date_fmt( $post->post_modified ),
			'permalink'     => get_permalink( $post->ID ),
			'preview_url'   => get_preview_post_link( $post->ID ),
		);
	}

	/** ONE payload for the whole builder screen. */
	public static function ajax_builder_load() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax.
		$bundle    = ! empty( $_POST['bundle'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$post      = $course_id ? get_post( $course_id ) : null;
		if ( $post && 'sv_bundle' === $post->post_type ) {
			$bundle = true;
		}
		if ( $course_id && ( ! $post || ! self::can_manage_post( $course_id ) ) ) {
			SV_Replica_Core::json_err( __( 'Course not found or not yours to edit.', 'skillzversity-lms' ), 403 );
		}

		$courses = array();
		foreach ( get_posts( array( 'post_type' => 'sv_course', 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ), 'posts_per_page' => 500, 'orderby' => 'title', 'order' => 'ASC' ) ) as $c ) {
			if ( $course_id && (int) $c->ID === $course_id ) {
				continue;
			}
			$courses[] = array( 'id' => (int) $c->ID, 'title' => $c->post_title, 'status' => $c->post_status );
		}
		$instructors = array();
		foreach ( get_users( array( 'capability' => 'sv_manage_courses', 'number' => 100 ) ) as $user ) {
			$instructors[] = array( 'id' => (int) $user->ID, 'name' => $user->display_name, 'avatar' => get_avatar_url( $user->ID, array( 'size' => 48 ) ) );
		}
		$matrix = SV_Replica_Core::settings_get( 'builder_matrix', array() );
		$role   = current_user_can( 'manage_options' ) ? 'admin' : 'instructor';
		$visibility = array();
		if ( is_array( $matrix ) ) {
			foreach ( $matrix as $key => $row ) {
				$visibility[ $key ] = ! isset( $row[ $role ] ) || ! empty( $row[ $role ] );
			}
		}

		SV_Replica_Core::json_ok( array(
			'bundle'      => $bundle ? 1 : 0,
			'course'      => $post ? ( $bundle ? self::bundle_payload( $post ) : self::course_payload( $post ) ) : null,
			'curriculum'  => ( $post && ! $bundle ) ? self::enriched_curriculum( $course_id ) : array(),
			'courses'     => $courses,
			'instructors' => $instructors,
			'fields'      => $visibility,
			'role'        => $role,
			'ai_available' => class_exists( 'SV_AI' ) && SV_AI::is_available() ? 1 : 0,
			'addons'      => array(
				'quiz'         => SV_Replica_Core::addon_enabled( 'quiz' ) ? 1 : 0,
				'assignments'  => SV_Replica_Core::addon_enabled( 'assignments' ) ? 1 : 0,
				'course_bundle' => SV_Replica_Core::addon_enabled( 'course_bundle' ) ? 1 : 0,
				'content_drip' => SV_Replica_Core::addon_enabled( 'content_drip' ) ? 1 : 0,
			),
		) );
	}

	// ---------------------------------------------------------------------
	// AJAX: course save / publish / status / duplicate
	// ---------------------------------------------------------------------

	/** @return array Decoded JSON array param (empty on failure). */
	private static function json_param( $key ) {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax by callers.
			return array();
		}
		$raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- decoded + sanitized by callers.
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$decoded = json_decode( (string) $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private static function post_str( $key, $default = '' ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax by callers.
	}

	public static function ajax_save_basics() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $course_id ) {
			self::guard_post( $course_id );
		}

		$title = self::post_str( 'title' );
		if ( '' === $title ) {
			$title = __( 'Untitled Course', 'skillzversity-lms' );
		}
		$content = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( $course_id ) {
			$post_data = array( 'ID' => $course_id, 'post_title' => $title, 'post_content' => $content );
		} else {
			$post_data = array(
				'post_type'   => 'sv_course',
				'post_status' => 'draft',
				'post_title'  => $title,
				'post_content' => $content,
				'post_author' => get_current_user_id(),
			);
		}
		$slug = sanitize_title( self::post_str( 'slug' ) );
		if ( '' !== $slug ) {
			$post_data['post_name'] = wp_unique_post_slug( $slug, $course_id, 'draft', 'sv_course', 0 );
		}
		// Author reassignment is admin-only.
		if ( $course_id && current_user_can( 'manage_options' ) && isset( $_POST['author_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$author_id = absint( $_POST['author_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $author_id && get_userdata( $author_id ) ) {
				$post_data['post_author'] = $author_id;
			}
		}
		$saved = $course_id ? wp_update_post( $post_data, true ) : wp_insert_post( $post_data, true );
		if ( is_wp_error( $saved ) ) {
			SV_Replica_Core::json_err( $saved->get_error_message() );
		}
		$course_id = (int) $saved;

		// Visibility + schedule.
		$visibility = sanitize_key( self::post_str( 'visibility', 'public' ) );
		if ( ! in_array( $visibility, array( 'public', 'password', 'private' ), true ) ) {
			$visibility = 'public';
		}
		update_post_meta( $course_id, '_sv_visibility', $visibility );
		$password = 'password' === $visibility ? self::post_str( 'password' ) : '';
		wp_update_post( array( 'ID' => $course_id, 'post_password' => $password ) );
		$schedule_at = '';
		if ( ! empty( $_POST['schedule_enabled'] ) && ! empty( $_POST['schedule_at'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$ts = strtotime( self::post_str( 'schedule_at' ) );
			$schedule_at = $ts ? date( 'Y-m-d H:i:s', $ts ) : '';
		}
		update_post_meta( $course_id, '_sv_schedule_at', $schedule_at );

		// General / drip / enrollment.
		if ( self::field_visible( 'level' ) ) {
			$level = sanitize_key( self::post_str( 'level', 'beginner' ) );
			update_post_meta( $course_id, '_sv_level', in_array( $level, array( 'beginner', 'intermediate', 'advanced' ), true ) ? $level : 'beginner' );
		}
		update_post_meta( $course_id, '_sv_public_course', ! empty( $_POST['public_course'] ) ? 1 : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $course_id, '_sv_qa_enabled', ! empty( $_POST['qa_enabled'] ) ? 1 : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$drip = sanitize_key( self::post_str( 'drip_mode', 'none' ) );
		if ( ! in_array( $drip, array( 'date', 'days', 'sequential', 'prerequisites', 'none' ), true ) ) {
			$drip = 'none';
		}
		update_post_meta( $course_id, '_sv_drip_mode', $drip );
		update_post_meta( $course_id, '_sv_p2_drip_interval_days', 'days' === $drip ? max( 0, absint( $_POST['drip_days'] ?? 0 ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $course_id, '_sv_sequential', 'sequential' === $drip ? 1 : 0 );
		update_post_meta( $course_id, '_sv_enrollment_cap', max( 0, absint( $_POST['enrollment_cap'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $course_id, '_sv_enroll_period_enabled', ! empty( $_POST['enroll_period'] ) ? 1 : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $course_id, '_sv_enroll_start', self::post_str( 'enroll_start' ) );
		update_post_meta( $course_id, '_sv_enroll_end', self::post_str( 'enroll_end' ) );
		update_post_meta( $course_id, '_sv_pause_enrollment', ! empty( $_POST['pause_enrollment'] ) ? 1 : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Thumbnail + intro video.
		if ( self::field_visible( 'thumbnail' ) ) {
			$thumb_id = absint( $_POST['thumbnail_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $thumb_id ) {
				set_post_thumbnail( $course_id, $thumb_id );
			} else {
				delete_post_thumbnail( $course_id );
			}
		}
		$intro = esc_url_raw( self::post_str( 'intro_video' ) );
		update_post_meta( $course_id, '_sv_preview_video', $intro );
		update_post_meta( $course_id, '_sv_intro_video_url', $intro );

		// Pricing (matrix-gated).
		if ( self::field_visible( 'price' ) && self::can_view_financials() ) {
			$price_type = 'paid' === self::post_str( 'price_type' ) ? 'paid' : 'free';
			update_post_meta( $course_id, '_sv_price_type', $price_type );
			$purchase = sanitize_key( self::post_str( 'purchase_option', 'one-time' ) );
			update_post_meta( $course_id, '_sv_purchase_option', in_array( $purchase, array( 'one-time', 'subscription', 'subscription-one-time', 'membership-only', 'all' ), true ) ? $purchase : 'one-time' );
			$regular = max( 0, (float) ( $_POST['regular_price'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$sale_raw = isset( $_POST['sale_price'] ) ? sanitize_text_field( wp_unslash( $_POST['sale_price'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$sale = '' === $sale_raw ? '' : max( 0, (float) $sale_raw );
			update_post_meta( $course_id, '_sv_regular_price', $regular );
			update_post_meta( $course_id, '_sv_sale_price', $sale );
			if ( 'paid' === $price_type ) {
				$product_id = SV_P2A_Core::sync_product( SV_Enrollment::product_id( $course_id ), $title, $regular, '_sv_course_id', $course_id );
				if ( $product_id ) {
					update_post_meta( $course_id, '_sv_product_id', $product_id );
					if ( function_exists( 'wc_get_product' ) ) {
						$product = wc_get_product( $product_id );
						if ( $product ) {
							$product->set_sale_price( '' === $sale ? '' : (string) $sale );
							$product->set_price( '' === $sale ? (string) $regular : (string) $sale );
							$product->save();
						}
					}
				}
			}
		}

		// Categories / tags / instructors.
		if ( self::field_visible( 'category' ) ) {
			$cat_ids = array_map( 'absint', self::json_param( 'categories' ) );
			wp_set_object_terms( $course_id, $cat_ids, 'sv_course_category' );
		}
		$tags = array_map( 'sanitize_text_field', self::json_param( 'tags' ) );
		wp_set_object_terms( $course_id, $tags, 'sv_course_tag' );
		if ( self::field_visible( 'instructor' ) ) {
			$instructors = array_values( array_unique( array_filter( array_map( 'absint', self::json_param( 'instructors' ) ) ) ) );
			// Stored as strings so the core visible-course LIKE lookup matches.
			update_post_meta( $course_id, '_sv_instructors', array_map( 'strval', $instructors ) );
			$primary = $instructors ? $instructors[0] : (int) get_post_field( 'post_author', $course_id );
			update_post_meta( $course_id, '_sv_instructor_id', $primary );
		}

		// Additional step fields (saved with basics payload).
		if ( isset( $_POST['learning_outcomes'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$outcomes = sanitize_textarea_field( wp_unslash( $_POST['learning_outcomes'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_learning_outcomes', $outcomes );
			update_post_meta( $course_id, '_sv_what_you_learn', $outcomes );
		}
		if ( isset( $_POST['target_audience'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_target_audience', sanitize_textarea_field( wp_unslash( $_POST['target_audience'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['materials'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$materials = sanitize_textarea_field( wp_unslash( $_POST['materials'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_materials_included', $materials );
			update_post_meta( $course_id, '_sv_materials', $materials );
		}
		if ( isset( $_POST['classroom_url'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_classroom_url', esc_url_raw( wp_unslash( $_POST['classroom_url'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['spotlight'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_spotlight', ! empty( $_POST['spotlight'] ) ? 1 : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['requirements'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_requirements', sanitize_textarea_field( wp_unslash( $_POST['requirements'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['duration_h'] ) || isset( $_POST['duration_m'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$dur_h = max( 0, absint( $_POST['duration_h'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$dur_m = min( 59, absint( $_POST['duration_m'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_duration_hours', $dur_h );
			update_post_meta( $course_id, '_sv_duration_minutes', $dur_m );
			update_post_meta( $course_id, '_sv_duration', $dur_h * 60 + $dur_m );
		}
		if ( isset( $_POST['certificate_template'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$cert = sanitize_key( wp_unslash( $_POST['certificate_template'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$valid = array( '', 'none' );
			if ( class_exists( 'SV_Settings_Cert' ) ) {
				$valid = array_merge( $valid, array_keys( SV_Settings_Cert::templates() ) );
			}
			update_post_meta( $course_id, '_sv_certificate_template', in_array( $cert, $valid, true ) ? $cert : '' );
		}
		if ( isset( $_POST['prerequisites'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$pre = array_values( array_filter( array_map( 'absint', self::json_param( 'prerequisites' ) ), function ( $id ) use ( $course_id ) {
				return $id !== $course_id;
			} ) );
			update_post_meta( $course_id, '_sv_prerequisites', $pre );
		}
		if ( isset( $_POST['attachments'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $course_id, '_sv_attachments', array_values( array_filter( array_map( 'absint', self::json_param( 'attachments' ) ) ) ) );
		}

		$post = get_post( $course_id );
		SV_Replica_Core::json_ok( array(
			'course_id'   => $course_id,
			'slug'        => $post->post_name,
			'status'      => $post->post_status,
			'permalink'   => get_permalink( $course_id ),
			'preview_url' => get_preview_post_link( $course_id ),
			'modified'    => SV_Replica_Core::date_fmt( $post->post_modified ),
		), __( 'Saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_publish() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$mode      = sanitize_key( self::post_str( 'mode', 'publish' ) );
		self::guard_post( $course_id );
		$result = self::apply_status( $course_id, $mode );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		$messages = array(
			'publish' => __( 'Course published.', 'skillzversity-lms' ),
			'pending' => __( 'Submitted for review.', 'skillzversity-lms' ),
			'future'  => __( 'Course scheduled.', 'skillzversity-lms' ),
			'private' => __( 'Course is private.', 'skillzversity-lms' ),
			'draft'   => __( 'Switched to draft.', 'skillzversity-lms' ),
			'trash'   => __( 'Moved to trash.', 'skillzversity-lms' ),
		);
		SV_Replica_Core::json_ok( array(
			'status'      => $result,
			'permalink'   => get_permalink( $course_id ),
			'preview_url' => get_preview_post_link( $course_id ),
		), $messages[ $result ] ?? __( 'Saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_course_status() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$status = sanitize_key( self::post_str( 'status' ) );
		self::guard_post( $id );
		$result = self::apply_status( $id, $status );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		SV_Replica_Core::json_ok( array( 'status' => $result, 'reload' => true ), __( 'Status updated.', 'skillzversity-lms' ) );
	}

	public static function ajax_course_delete() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $id );
		if ( ! wp_delete_post( $id, true ) ) {
			SV_Replica_Core::json_err( __( 'Could not delete.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Deleted permanently.', 'skillzversity-lms' ) );
	}

	/** Clone one curriculum item post (quiz question IDs regenerated). */
	private static function clone_item( $item_id, $new_course_id ) {
		$orig = get_post( $item_id );
		if ( ! $orig ) {
			return 0;
		}
		$new_id = wp_insert_post( array(
			'post_type'    => $orig->post_type,
			'post_status'  => 'publish',
			'post_title'   => $orig->post_title,
			'post_content' => $orig->post_content,
			'post_excerpt' => $orig->post_excerpt,
			'post_author'  => get_current_user_id(),
		), true );
		if ( is_wp_error( $new_id ) ) {
			return 0;
		}
		foreach ( get_post_meta( $item_id ) as $key => $values ) {
			if ( in_array( $key, array( '_edit_lock', '_edit_last' ), true ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				update_post_meta( $new_id, $key, maybe_unserialize( $value ) );
			}
		}
		if ( 'sv_quiz' === $orig->post_type ) {
			$questions = SV_CPT::get_questions( $item_id );
			foreach ( $questions as $i => $q ) {
				$questions[ $i ]['id'] = wp_generate_uuid4();
			}
			update_post_meta( $new_id, '_sv_questions', wp_json_encode( $questions ) );
		}
		$thumb = get_post_thumbnail_id( $item_id );
		if ( $thumb ) {
			set_post_thumbnail( $new_id, $thumb );
		}
		update_post_meta( $new_id, '_sv_course_id', (int) $new_course_id );
		return (int) $new_id;
	}

	public static function ajax_course_duplicate() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $id );
		$orig = get_post( $id );

		$new_id = wp_insert_post( array(
			'post_type'    => $orig->post_type,
			'post_status'  => 'draft',
			'post_title'   => sprintf(
				/* translators: %s: course title */
				__( '%s (Copy)', 'skillzversity-lms' ),
				$orig->post_title
			),
			'post_content' => $orig->post_content,
			'post_excerpt' => $orig->post_excerpt,
			'post_author'  => get_current_user_id(),
		), true );
		if ( is_wp_error( $new_id ) ) {
			SV_Replica_Core::json_err( $new_id->get_error_message() );
		}
		foreach ( get_post_meta( $id ) as $key => $values ) {
			if ( in_array( $key, array( '_edit_lock', '_edit_last', '_sv_product_id', '_sv_bundle_product_id', '_sv_curriculum', '_sv_schedule_at' ), true ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				update_post_meta( $new_id, $key, maybe_unserialize( $value ) );
			}
		}
		$thumb = get_post_thumbnail_id( $id );
		if ( $thumb ) {
			set_post_thumbnail( $new_id, $thumb );
		}
		foreach ( array( 'sv_course_category', 'sv_course_tag' ) as $taxonomy ) {
			$terms = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) && $terms ) {
				wp_set_object_terms( $new_id, $terms, $taxonomy );
			}
		}

		if ( 'sv_bundle' === $orig->post_type ) {
			$product_id = SV_P2A_Core::sync_product( 0, get_the_title( $new_id ), (float) get_post_meta( $new_id, '_sv_bundle_price', true ), '_sv_bundle_id', $new_id );
			if ( $product_id ) {
				update_post_meta( $new_id, '_sv_bundle_product_id', $product_id );
			}
		} else {
			// Deep-copy the curriculum with cloned item posts.
			$new_curriculum = array();
			foreach ( SV_CPT::get_curriculum( $id ) as $topic ) {
				$items = array();
				foreach ( $topic['items'] as $item ) {
					$cloned = self::clone_item( $item['id'], $new_id );
					if ( $cloned ) {
						$items[] = array( 'type' => $item['type'], 'id' => $cloned );
					}
				}
				$new_curriculum[] = array( 'id' => wp_generate_uuid4(), 'title' => $topic['title'], 'summary' => $topic['summary'], 'items' => $items );
			}
			SV_CPT::save_curriculum( $new_id, $new_curriculum );
			if ( 'paid' === SV_Enrollment::price_type( $new_id ) && self::can_view_financials() ) {
				$product_id = SV_P2A_Core::sync_product( 0, get_the_title( $new_id ), (float) get_post_meta( $new_id, '_sv_regular_price', true ), '_sv_course_id', $new_id );
				if ( $product_id ) {
					update_post_meta( $new_id, '_sv_product_id', $product_id );
				}
			}
		}

		SV_Replica_Core::json_ok( array( 'course_id' => (int) $new_id, 'reload' => true ), __( 'Duplicated successfully.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// AJAX: curriculum + items
	// ---------------------------------------------------------------------

	public static function ajax_curriculum_save() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		$curriculum = SV_CPT::save_curriculum( $course_id, self::json_param( 'curriculum' ) );
		SV_Replica_Core::json_ok( array( 'curriculum' => self::enriched_curriculum( $course_id ) ), __( 'Curriculum saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_item_create() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$topic_id  = sanitize_key( self::post_str( 'topic_id' ) );
		$type      = sanitize_key( self::post_str( 'type', 'lesson' ) );
		self::guard_post( $course_id );
		if ( ! in_array( $type, array( 'lesson', 'quiz', 'assignment', 'live' ), true ) ) {
			SV_Replica_Core::json_err( __( 'Unknown item type.', 'skillzversity-lms' ) );
		}
		$titles = array(
			'lesson'     => __( 'New Lesson', 'skillzversity-lms' ),
			'quiz'       => __( 'New Quiz', 'skillzversity-lms' ),
			'assignment' => __( 'New Assignment', 'skillzversity-lms' ),
			'live'       => __( 'Live Lesson', 'skillzversity-lms' ),
		);
		$item_id = wp_insert_post( array(
			'post_type'   => 'quiz' === $type ? 'sv_quiz' : 'sv_lesson',
			'post_status' => 'publish',
			'post_title'  => $titles[ $type ],
			'post_author' => get_current_user_id(),
		), true );
		if ( is_wp_error( $item_id ) ) {
			SV_Replica_Core::json_err( $item_id->get_error_message() );
		}
		update_post_meta( $item_id, '_sv_course_id', $course_id );
		if ( 'quiz' === $type ) {
			update_post_meta( $item_id, '_sv_questions', wp_json_encode( array() ) );
			SV_Replica_Quiz::save_settings( $item_id, array() );
		} elseif ( 'assignment' === $type ) {
			update_post_meta( $item_id, '_sv_lesson_type', 'assignment' );
			update_post_meta( $item_id, '_sv_assignment_total_points', 100 );
			update_post_meta( $item_id, '_sv_assignment_min_pass_points', 50 );
			update_post_meta( $item_id, '_sv_p2_assign_pass', 50 );
		} elseif ( 'live' === $type ) {
			update_post_meta( $item_id, '_sv_lesson_type', 'live' );
			update_post_meta( $item_id, '_sv_live_platform', sanitize_key( self::post_str( 'platform', 'meet' ) ) );
		} else {
			update_post_meta( $item_id, '_sv_lesson_type', 'text' );
		}

		$curriculum = SV_CPT::get_curriculum( $course_id );
		$placed = false;
		foreach ( $curriculum as $i => $topic ) {
			if ( $topic_id && $topic['id'] !== $topic_id ) {
				continue;
			}
			$curriculum[ $i ]['items'][] = array( 'type' => $type, 'id' => (int) $item_id );
			$placed = true;
			break;
		}
		if ( ! $placed ) {
			$curriculum[] = array( 'id' => wp_generate_uuid4(), 'title' => __( 'New Topic', 'skillzversity-lms' ), 'summary' => '', 'items' => array( array( 'type' => $type, 'id' => (int) $item_id ) ) );
		}
		SV_CPT::save_curriculum( $course_id, $curriculum );

		SV_Replica_Core::json_ok( array(
			'item'       => self::item_summary( array( 'type' => $type, 'id' => (int) $item_id ) ),
			'curriculum' => self::enriched_curriculum( $course_id ),
		), __( 'Added.', 'skillzversity-lms' ) );
	}

	public static function ajax_item_duplicate() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$item_id   = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		$cloned = self::clone_item( $item_id, $course_id );
		if ( ! $cloned ) {
			SV_Replica_Core::json_err( __( 'Could not duplicate that item.', 'skillzversity-lms' ) );
		}
		wp_update_post( array( 'ID' => $cloned, 'post_title' => sprintf( __( '%s (Copy)', 'skillzversity-lms' ), get_the_title( $item_id ) ) ) );
		$curriculum = SV_CPT::get_curriculum( $course_id );
		foreach ( $curriculum as $ti => $topic ) {
			foreach ( $topic['items'] as $ii => $item ) {
				if ( (int) $item['id'] === $item_id ) {
					array_splice( $curriculum[ $ti ]['items'], $ii + 1, 0, array( array( 'type' => $item['type'], 'id' => $cloned ) ) );
					break 2;
				}
			}
		}
		SV_CPT::save_curriculum( $course_id, $curriculum );
		SV_Replica_Core::json_ok( array( 'curriculum' => self::enriched_curriculum( $course_id ) ), __( 'Duplicated successfully.', 'skillzversity-lms' ) );
	}

	public static function ajax_item_delete() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$item_id   = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		$curriculum = SV_CPT::get_curriculum( $course_id );
		foreach ( $curriculum as $ti => $topic ) {
			$curriculum[ $ti ]['items'] = array_values( array_filter( $topic['items'], function ( $item ) use ( $item_id ) {
				return (int) $item['id'] !== $item_id;
			} ) );
		}
		SV_CPT::save_curriculum( $course_id, $curriculum );
		global $wpdb;
		$live_table = SV_DB::table( 'live_sessions' );
		$wpdb->delete( $live_table, array( 'lesson_id' => $item_id ), array( '%d' ) );
		wp_trash_post( $item_id );
		SV_Replica_Core::json_ok( array( 'curriculum' => self::enriched_curriculum( $course_id ) ), __( 'Deleted.', 'skillzversity-lms' ) );
	}

	/** Editor payload for one curriculum item. */
	public static function ajax_item_load() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$item_id   = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$type      = sanitize_key( self::post_str( 'type', 'lesson' ) );
		self::guard_post( $course_id );
		$post = get_post( $item_id );
		if ( ! $post ) {
			SV_Replica_Core::json_err( __( 'Item not found.', 'skillzversity-lms' ), 404 );
		}

		if ( 'quiz' === $type ) {
			SV_Replica_Core::json_ok( array( 'item' => SV_Replica_Quiz::quiz_payload( $item_id ) ) );
		}
		if ( 'assignment' === $type ) {
			$attachments = array();
			foreach ( array_map( 'absint', (array) get_post_meta( $item_id, '_sv_assignment_attachments', true ) ) as $att_id ) {
				if ( $att_id ) {
					$attachments[] = array( 'id' => $att_id, 'title' => get_the_title( $att_id ), 'url' => wp_get_attachment_url( $att_id ) );
				}
			}
			SV_Replica_Core::json_ok( array( 'item' => array(
				'id'              => (int) $item_id,
				'title'           => $post->post_title,
				'content'         => $post->post_content,
				'attachments'     => $attachments,
				'time_limit_value' => (int) get_post_meta( $item_id, '_sv_assignment_time_limit_value', true ),
				'time_limit_unit' => (string) ( get_post_meta( $item_id, '_sv_assignment_time_limit_unit', true ) ?: 'days' ),
				'deadline_from_start' => (int) get_post_meta( $item_id, '_sv_assignment_deadline_from_start', true ),
				'total_points'    => (int) ( get_post_meta( $item_id, '_sv_assignment_total_points', true ) ?: 100 ),
				'min_pass_points' => (int) ( get_post_meta( $item_id, '_sv_assignment_min_pass_points', true ) ?: 50 ),
				'file_limit'      => (int) ( get_post_meta( $item_id, '_sv_assignment_file_limit', true ) ?: 1 ),
				'max_file_mb'     => (int) ( get_post_meta( $item_id, '_sv_p2_assign_max_mb', true ) ?: 10 ),
				'allow_resubmission' => (int) get_post_meta( $item_id, '_sv_assignment_allow_resubmission', true ),
				'max_attempts'    => (int) ( get_post_meta( $item_id, '_sv_assignment_max_attempts', true ) ?: 3 ),
			) ) );
		}
		if ( 'live' === $type ) {
			global $wpdb;
			$table = SV_DB::table( 'live_sessions' );
			$session = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE lesson_id = %d ORDER BY starts_at DESC LIMIT 1", $item_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$starts = $session ? $session->starts_at : (string) get_post_meta( $item_id, '_sv_live_starts_at', true );
			$duration = 60;
			if ( $session ) {
				$duration = max( 5, (int) round( ( strtotime( $session->ends_at ) - strtotime( $session->starts_at ) ) / 60 ) );
			}
			SV_Replica_Core::json_ok( array( 'item' => array(
				'id'           => (int) $item_id,
				'title'        => $post->post_title,
				'content'      => $post->post_content,
				'platform'     => $session ? $session->platform : (string) ( get_post_meta( $item_id, '_sv_live_platform', true ) ?: 'meet' ),
				'starts_at'    => $starts ? str_replace( ' ', 'T', substr( $starts, 0, 16 ) ) : '',
				'duration_min' => $duration,
				'join_url'     => $session ? $session->join_url : (string) get_post_meta( $item_id, '_sv_live_join_url', true ),
			) ) );
		}

		// Lesson.
		$seconds = (int) get_post_meta( $item_id, '_sv_duration_seconds', true );
		if ( ! $seconds ) {
			$seconds = (int) get_post_meta( $item_id, '_sv_duration', true ) * 60;
		}
		$files = array();
		foreach ( array_map( 'absint', (array) get_post_meta( $item_id, '_sv_exercise_files', true ) ) as $file_id ) {
			if ( $file_id ) {
				$files[] = array( 'id' => $file_id, 'title' => get_the_title( $file_id ), 'url' => wp_get_attachment_url( $file_id ) );
			}
		}
		$thumb_id = (int) get_post_thumbnail_id( $item_id );
		SV_Replica_Core::json_ok( array( 'item' => array(
			'id'            => (int) $item_id,
			'title'         => $post->post_title,
			'content'       => $post->post_content,
			'video_url'     => (string) get_post_meta( $item_id, '_sv_video_url', true ),
			'duration_h'    => (int) floor( $seconds / 3600 ),
			'duration_m'    => (int) floor( ( $seconds % 3600 ) / 60 ),
			'duration_s'    => $seconds % 60,
			'thumbnail_id'  => $thumb_id,
			'thumbnail_url' => $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'medium' ) : '',
			'exercise_files' => $files,
			'is_preview'    => (int) get_post_meta( $item_id, '_sv_is_preview', true ),
			'drip_type'     => (string) get_post_meta( $item_id, '_sv_p2_drip_type', true ),
			'drip_days'     => (int) get_post_meta( $item_id, '_sv_p2_drip_days', true ),
			'drip_date'     => (string) get_post_meta( $item_id, '_sv_p2_drip_date', true ),
		) ) );
	}

	// ---------------------------------------------------------------------
	// AJAX: item editors
	// ---------------------------------------------------------------------

	public static function ajax_lesson_save() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$lesson_id = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		if ( ! $lesson_id || 'sv_lesson' !== get_post_type( $lesson_id ) ) {
			SV_Replica_Core::json_err( __( 'Lesson not found.', 'skillzversity-lms' ), 404 );
		}
		$title   = self::post_str( 'title' ) ?: __( 'Untitled Lesson', 'skillzversity-lms' );
		$content = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		wp_update_post( array( 'ID' => $lesson_id, 'post_title' => $title, 'post_content' => $content ) );

		$video = self::post_str( 'video_url' );
		$video = false !== strpos( $video, '[' ) ? $video : esc_url_raw( $video );
		update_post_meta( $lesson_id, '_sv_video_url', $video );
		update_post_meta( $lesson_id, '_sv_lesson_type', '' === $video ? 'text' : ( false !== strpos( $video, '[' ) ? 'embed' : 'video' ) );

		$seconds = max( 0, absint( $_POST['duration_h'] ?? 0 ) ) * 3600 + min( 59, absint( $_POST['duration_m'] ?? 0 ) ) * 60 + min( 59, absint( $_POST['duration_s'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $lesson_id, '_sv_duration_seconds', $seconds );
		update_post_meta( $lesson_id, '_sv_duration', (int) round( $seconds / 60 ) );

		$thumb_id = absint( $_POST['thumbnail_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $thumb_id ) {
			set_post_thumbnail( $lesson_id, $thumb_id );
		} else {
			delete_post_thumbnail( $lesson_id );
		}
		$files = array_values( array_filter( array_map( 'absint', self::json_param( 'exercise_files' ) ) ) );
		update_post_meta( $lesson_id, '_sv_exercise_files', $files );
		if ( $files ) {
			update_post_meta( $lesson_id, '_sv_attachment_url', wp_get_attachment_url( $files[0] ) );
			update_post_meta( $lesson_id, '_sv_attachment_label', get_the_title( $files[0] ) );
		} else {
			update_post_meta( $lesson_id, '_sv_attachment_url', '' );
			update_post_meta( $lesson_id, '_sv_attachment_label', '' );
		}
		update_post_meta( $lesson_id, '_sv_is_preview', ! empty( $_POST['is_preview'] ) ? 1 : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$drip_type = sanitize_key( self::post_str( 'drip_type' ) );
		if ( ! in_array( $drip_type, array( '', 'none', 'days', 'date' ), true ) ) {
			$drip_type = '';
		}
		update_post_meta( $lesson_id, '_sv_p2_drip_type', $drip_type );
		update_post_meta( $lesson_id, '_sv_p2_drip_days', max( 0, absint( $_POST['drip_days'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$drip_date = self::post_str( 'drip_date' );
		update_post_meta( $lesson_id, '_sv_p2_drip_date', $drip_date && strtotime( $drip_date ) ? date( 'Y-m-d H:i:s', strtotime( $drip_date ) ) : '' );
		update_post_meta( $lesson_id, '_sv_course_id', $course_id );

		SV_Replica_Core::json_ok( array( 'item' => self::item_summary( array( 'type' => 'lesson', 'id' => $lesson_id ) ) ), __( 'Lesson saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_quiz_save() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$quiz_id   = isset( $_POST['quiz_id'] ) ? absint( $_POST['quiz_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		if ( ! $quiz_id || 'sv_quiz' !== get_post_type( $quiz_id ) ) {
			SV_Replica_Core::json_err( __( 'Quiz not found.', 'skillzversity-lms' ), 404 );
		}
		$title = self::post_str( 'title' ) ?: __( 'Untitled Quiz', 'skillzversity-lms' );
		wp_update_post( array( 'ID' => $quiz_id, 'post_title' => $title ) );
		$questions = SV_Replica_Quiz::sanitize_questions( self::json_param( 'questions' ) );
		update_post_meta( $quiz_id, '_sv_questions', wp_json_encode( $questions ) );
		$settings = SV_Replica_Quiz::save_settings( $quiz_id, self::json_param( 'settings' ) );
		update_post_meta( $quiz_id, '_sv_course_id', $course_id );
		SV_Replica_Core::json_ok( array(
			'item'      => self::item_summary( array( 'type' => 'quiz', 'id' => $quiz_id ) ),
			'questions' => $questions,
			'settings'  => $settings,
		), __( 'Quiz saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_assignment_save() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$lesson_id = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		if ( ! $lesson_id || 'sv_lesson' !== get_post_type( $lesson_id ) ) {
			SV_Replica_Core::json_err( __( 'Assignment not found.', 'skillzversity-lms' ), 404 );
		}
		$title   = self::post_str( 'title' ) ?: __( 'Untitled Assignment', 'skillzversity-lms' );
		$content = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		wp_update_post( array( 'ID' => $lesson_id, 'post_title' => $title, 'post_content' => $content ) );
		update_post_meta( $lesson_id, '_sv_lesson_type', 'assignment' );
		update_post_meta( $lesson_id, '_sv_p2_assign_instructions', $content );
		update_post_meta( $lesson_id, '_sv_course_id', $course_id );

		$attachments = array_values( array_filter( array_map( 'absint', self::json_param( 'attachments' ) ) ) );
		update_post_meta( $lesson_id, '_sv_assignment_attachments', $attachments );
		if ( $attachments ) {
			update_post_meta( $lesson_id, '_sv_attachment_url', wp_get_attachment_url( $attachments[0] ) );
			update_post_meta( $lesson_id, '_sv_attachment_label', get_the_title( $attachments[0] ) );
		}

		$unit = sanitize_key( self::post_str( 'time_limit_unit', 'days' ) );
		update_post_meta( $lesson_id, '_sv_assignment_time_limit_value', max( 0, absint( $_POST['time_limit_value'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $lesson_id, '_sv_assignment_time_limit_unit', in_array( $unit, array( 'hours', 'days', 'weeks' ), true ) ? $unit : 'days' );
		$from_start = ! empty( $_POST['deadline_from_start'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $lesson_id, '_sv_assignment_deadline_from_start', $from_start );
		if ( $from_start ) {
			// Relative deadlines are stored in the _sv_assignment_* meta;
			// the fixed due date used by the legacy config is cleared.
			update_post_meta( $lesson_id, '_sv_p2_assign_due', '' );
		}

		$total   = max( 1, absint( $_POST['total_points'] ?? 100 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$minpass = min( $total, max( 0, absint( $_POST['min_pass_points'] ?? 50 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $lesson_id, '_sv_assignment_total_points', $total );
		update_post_meta( $lesson_id, '_sv_assignment_min_pass_points', $minpass );
		update_post_meta( $lesson_id, '_sv_p2_assign_pass', max( 1, min( 100, (int) round( $minpass / $total * 100 ) ) ) );
		update_post_meta( $lesson_id, '_sv_assignment_file_limit', max( 1, absint( $_POST['file_limit'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $lesson_id, '_sv_p2_assign_max_mb', max( 1, absint( $_POST['max_file_mb'] ?? 10 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$resubmit = ! empty( $_POST['allow_resubmission'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_post_meta( $lesson_id, '_sv_assignment_allow_resubmission', $resubmit );
		update_post_meta( $lesson_id, '_sv_assignment_max_attempts', $resubmit ? max( 1, absint( $_POST['max_attempts'] ?? 3 ) ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		SV_Replica_Core::json_ok( array( 'item' => self::item_summary( array( 'type' => 'assignment', 'id' => $lesson_id ) ) ), __( 'Assignment saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_live_save() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$lesson_id = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard_post( $course_id );
		if ( ! $lesson_id || 'sv_lesson' !== get_post_type( $lesson_id ) ) {
			SV_Replica_Core::json_err( __( 'Live lesson not found.', 'skillzversity-lms' ), 404 );
		}
		$title    = self::post_str( 'title' ) ?: __( 'Live Lesson', 'skillzversity-lms' );
		$platform = sanitize_key( self::post_str( 'platform', 'meet' ) );
		if ( ! in_array( $platform, array( 'meet', 'zoom', 'other' ), true ) ) {
			$platform = 'other';
		}
		$starts_ts = strtotime( self::post_str( 'starts_at' ) );
		if ( ! $starts_ts ) {
			SV_Replica_Core::json_err( __( 'Pick a start date and time.', 'skillzversity-lms' ) );
		}
		$duration = max( 5, absint( $_POST['duration_min'] ?? 60 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$join_url = esc_url_raw( self::post_str( 'join_url' ) );
		$desc     = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		wp_update_post( array( 'ID' => $lesson_id, 'post_title' => $title, 'post_content' => $desc ) );
		update_post_meta( $lesson_id, '_sv_lesson_type', 'live' );
		update_post_meta( $lesson_id, '_sv_course_id', $course_id );
		update_post_meta( $lesson_id, '_sv_live_platform', $platform );
		update_post_meta( $lesson_id, '_sv_live_starts_at', date( 'Y-m-d H:i:s', $starts_ts ) );
		update_post_meta( $lesson_id, '_sv_live_join_url', $join_url );
		if ( isset( $_POST['meeting_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $lesson_id, '_sv_live_meeting_id', sanitize_text_field( wp_unslash( $_POST['meeting_id'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['start_url'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $lesson_id, '_sv_live_start_url', esc_url_raw( wp_unslash( $_POST['start_url'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		// Upsert the live_sessions row (via SV_P2_Live when available).
		global $wpdb;
		$table = SV_DB::table( 'live_sessions' );
		$existing_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE lesson_id = %d ORDER BY starts_at DESC LIMIT 1", $lesson_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data = array(
			'title'       => $title,
			'description' => $desc,
			'starts_at'   => date( 'Y-m-d H:i:s', $starts_ts ),
			'ends_at'     => date( 'Y-m-d H:i:s', $starts_ts + $duration * MINUTE_IN_SECONDS ),
			'platform'    => $platform,
			'join_url'    => $join_url,
			'lesson_id'   => $lesson_id,
		);
		if ( class_exists( 'SV_P2_Live' ) && method_exists( 'SV_P2_Live', 'save' ) ) {
			$saved = SV_P2_Live::save( get_current_user_id(), $course_id, $data, $existing_id );
			if ( is_wp_error( $saved ) ) {
				SV_Replica_Core::json_err( $saved->get_error_message() );
			}
		} else {
			$row = array_merge( $data, array( 'course_id' => $course_id, 'host_id' => get_current_user_id() ) );
			if ( $existing_id ) {
				$wpdb->update( $table, $row, array( 'id' => $existing_id ) );
			} else {
				$row['created_at'] = current_time( 'mysql' );
				$wpdb->insert( $table, $row );
			}
		}

		SV_Replica_Core::json_ok( array( 'item' => self::item_summary( array( 'type' => 'live', 'id' => $lesson_id ) ) ), __( 'Live lesson saved.', 'skillzversity-lms' ) );
	}

	/** Meeting auto-creation hook point (platform segment implements). */
	public static function ajax_live_create_meeting() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$platform = sanitize_key( self::post_str( 'platform', 'meet' ) );
		if ( ! in_array( $platform, array( 'zoom', 'meet' ), true ) ) {
			$platform = 'meet';
		}
		$user = wp_get_current_user();
		$args = array(
			'title'      => self::post_str( 'title' ),
			'starts_at'  => self::post_str( 'starts_at' ),
			'duration'   => max( 5, absint( $_POST['duration'] ?? 60 ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'description' => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'timezone'   => wp_timezone_string(),
			'host_email' => $user ? $user->user_email : '',
			'course_id'  => isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		/**
		 * Create a Zoom/Meet meeting.
		 *
		 * @param null|array|WP_Error $result   Null to fall back to a manual join URL.
		 * @param string              $platform 'zoom' or 'meet'.
		 * @param array               $args     title, starts_at, duration (minutes),
		 *                                      description, timezone, host_email.
		 * @return array{join_url:string,start_url:string,id:mixed,platform:string}|WP_Error
		 */
		$result = apply_filters( 'sv_replica_create_meeting', null, $platform, $args );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_ok( array(
				'join_url' => '',
				'manual'   => 1,
			), $result->get_error_message() );
		}
		if ( is_array( $result ) && ! empty( $result['join_url'] ) ) {
			SV_Replica_Core::json_ok( array(
				'join_url'  => esc_url_raw( $result['join_url'] ),
				'start_url' => isset( $result['start_url'] ) ? esc_url_raw( $result['start_url'] ) : '',
				'meeting_id' => $result['id'] ?? '',
				'platform'  => $result['platform'] ?? $platform,
				'manual'    => 0,
			), __( 'Meeting created.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::json_ok( array(
			'join_url' => '',
			'manual'   => 1,
		), __( 'Automatic meeting creation is not connected yet — create the meeting in Zoom/Google Meet and paste its join URL here.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// AJAX: AI, categories, bundles, oEmbed
	// ---------------------------------------------------------------------

	public static function ajax_ai() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$mode      = sanitize_key( self::post_str( 'mode', 'titles' ) );
		$topic     = self::post_str( 'topic' );
		$level     = sanitize_key( self::post_str( 'level', 'beginner' ) );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $topic ) {
			SV_Replica_Core::json_err( __( 'Enter a topic first.', 'skillzversity-lms' ) );
		}
		if ( ! class_exists( 'SV_AI' ) || ! SV_AI::is_available() ) {
			SV_Replica_Core::json_err( __( 'AI is unavailable right now — add an AI key in Settings to enable generation.', 'skillzversity-lms' ) );
		}

		if ( 'outline' === $mode ) {
			if ( ! $course_id ) {
				SV_Replica_Core::json_err( __( 'Save the course basics first, then generate the outline.', 'skillzversity-lms' ) );
			}
			self::guard_post( $course_id );
			$outline = SV_AI::course_outline( $topic, $level, get_current_user_id() );
			if ( is_wp_error( $outline ) ) {
				SV_Replica_Core::json_err( $outline->get_error_message() );
			}
			$curriculum = SV_CPT::get_curriculum( $course_id );
			foreach ( $outline as $topic_row ) {
				$items = array();
				foreach ( (array) ( $topic_row['lessons'] ?? array() ) as $lesson_title ) {
					$lesson_id = wp_insert_post( array(
						'post_type'   => 'sv_lesson',
						'post_status' => 'publish',
						'post_title'  => $lesson_title,
						'post_author' => get_current_user_id(),
					) );
					if ( $lesson_id ) {
						update_post_meta( $lesson_id, '_sv_lesson_type', 'text' );
						update_post_meta( $lesson_id, '_sv_course_id', $course_id );
						$items[] = array( 'type' => 'lesson', 'id' => (int) $lesson_id );
					}
				}
				$curriculum[] = array( 'id' => wp_generate_uuid4(), 'title' => $topic_row['title'], 'summary' => '', 'items' => $items );
			}
			SV_CPT::save_curriculum( $course_id, $curriculum );
			SV_Replica_Core::json_ok( array( 'curriculum' => self::enriched_curriculum( $course_id ) ), __( 'Outline added to the curriculum.', 'skillzversity-lms' ) );
		}

		if ( 'description' === $mode ) {
			$prompt = sprintf( 'Write a compelling course description (3 short paragraphs, plain text, no markdown) for a %s-level course about "%s".', $level, $topic );
			$result = SV_AI::complete( $prompt, 'You write clear, motivating course descriptions.' );
			if ( is_wp_error( $result ) ) {
				SV_Replica_Core::json_err( $result->get_error_message() );
			}
			SV_Replica_Core::json_ok( array( 'text' => sanitize_textarea_field( $result ) ) );
		}

		// Titles.
		$prompt = sprintf( 'Suggest 5 short, appealing course titles for a %s-level course about "%s". Return one title per line, no numbering, no quotes.', $level, $topic );
		$result = SV_AI::complete( $prompt, 'You write concise, benefit-driven course titles.' );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		$titles = array_values( array_filter( array_map( function ( $line ) {
			return sanitize_text_field( preg_replace( '/^[\d\.\-\)\s"]+/', '', trim( $line ) ) );
		}, preg_split( '/\r?\n/', (string) $result ) ) ) );
		SV_Replica_Core::json_ok( array( 'titles' => array_slice( $titles, 0, 5 ) ) );
	}

	public static function ajax_add_category() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$name   = self::post_str( 'name' );
		$parent = isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $name ) {
			SV_Replica_Core::json_err( __( 'Enter a category name.', 'skillzversity-lms' ) );
		}
		$result = wp_insert_term( $name, 'sv_course_category', array( 'parent' => $parent ) );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		SV_Replica_Core::json_ok( array( 'term_id' => (int) $result['term_id'], 'name' => $name ), __( 'Category added.', 'skillzversity-lms' ) );
	}

	public static function ajax_bundle_save() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$bundle_id = isset( $_POST['bundle_id'] ) ? absint( $_POST['bundle_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $bundle_id ) {
			self::guard_post( $bundle_id );
		}
		$saved = SV_P2_Commerce::save_bundle( array(
			'bundle_id'   => $bundle_id,
			'name'        => self::post_str( 'title' ),
			'description' => isset( $_POST['content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['content'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'price'       => self::can_view_financials() ? max( 0, (float) ( $_POST['price'] ?? 0 ) ) : ( $bundle_id ? (float) get_post_meta( $bundle_id, '_sv_bundle_price', true ) : 0 ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'course_ids'  => array_map( 'absint', self::json_param( 'course_ids' ) ),
		) );
		if ( is_wp_error( $saved ) ) {
			SV_Replica_Core::json_err( $saved->get_error_message() );
		}
		$bundle_id = (int) $saved;
		// save_bundle() forces publish; honour the builder's draft intent.
		$want_status = sanitize_key( self::post_str( 'status', 'draft' ) );
		if ( 'draft' === $want_status ) {
			wp_update_post( array( 'ID' => $bundle_id, 'post_status' => 'draft' ) );
		}
		$slug = sanitize_title( self::post_str( 'slug' ) );
		if ( '' !== $slug ) {
			wp_update_post( array( 'ID' => $bundle_id, 'post_name' => wp_unique_post_slug( $slug, $bundle_id, 'draft', 'sv_bundle', 0 ) ) );
		}
		$thumb_id = absint( $_POST['thumbnail_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $thumb_id ) {
			set_post_thumbnail( $bundle_id, $thumb_id );
		} else {
			delete_post_thumbnail( $bundle_id );
		}
		wp_set_object_terms( $bundle_id, array_map( 'absint', self::json_param( 'categories' ) ), 'sv_course_category' );
		wp_set_object_terms( $bundle_id, array_map( 'sanitize_text_field', self::json_param( 'tags' ) ), 'sv_course_tag' );

		$post = get_post( $bundle_id );
		SV_Replica_Core::json_ok( array(
			'course_id'   => $bundle_id,
			'slug'        => $post->post_name,
			'status'      => $post->post_status,
			'permalink'   => get_permalink( $bundle_id ),
			'preview_url' => get_preview_post_link( $bundle_id ),
			'modified'    => SV_Replica_Core::date_fmt( $post->post_modified ),
		), __( 'Bundle saved.', 'skillzversity-lms' ) );
	}

	/** Video source detection + oEmbed thumbnail/duration (best effort). */
	public static function ajax_oembed() {
		SV_Replica_Core::check_ajax( 'sv_manage_courses' );
		$url = esc_url_raw( self::post_str( 'url' ) );
		if ( '' === $url ) {
			SV_Replica_Core::json_err( __( 'Enter a video URL first.', 'skillzversity-lms' ) );
		}
		$source = 'other';
		if ( preg_match( '/(youtube\.com|youtu\.be)/i', $url ) ) {
			$source = 'youtube';
		} elseif ( preg_match( '/vimeo\.com/i', $url ) ) {
			$source = 'vimeo';
		} elseif ( preg_match( '/\.(mp4|webm|mov)(\?|$)/i', $url ) ) {
			$source = 'mp4';
		}
		$thumb = '';
		$duration = 0;
		$title = '';
		if ( in_array( $source, array( 'youtube', 'vimeo' ), true ) && function_exists( '_wp_oembed_get_object' ) ) {
			$data = _wp_oembed_get_object()->get_data( $url );
			if ( $data ) {
				$thumb    = (string) ( $data->thumbnail_url ?? '' );
				$duration = (int) ( $data->duration ?? 0 );
				$title    = (string) ( $data->title ?? '' );
			}
		}
		SV_Replica_Core::json_ok( array(
			'source'   => $source,
			'thumb'    => $thumb,
			'duration' => $duration,
			'title'    => $title,
		) );
	}
}
