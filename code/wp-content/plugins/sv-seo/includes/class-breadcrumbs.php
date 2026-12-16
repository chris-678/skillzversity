<?php
/** Breadcrumb trail builder shared by visible breadcrumbs and BreadcrumbList schema. @package Skillzversity\Seo */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

final class Breadcrumbs {
	/** Trail of ['name','url'] items (last = current, url may be ''). Filter: sv_seo_breadcrumbs_trail. @return array<int,array{name:string,url:string}> */
	public static function trail(): array {
		$trail = array( array( 'name' => __( 'Home', 'sv-seo' ), 'url' => home_url( '/' ) ) );
		if ( is_home() && ! is_front_page() ) {
			$trail[] = array( 'name' => __( 'Articles', 'sv-seo' ), 'url' => '' );
			return (array) apply_filters( 'sv_seo_breadcrumbs_trail', $trail );
		}
		if ( is_category() ) {
			$term = get_queried_object();
			$trail[] = array( 'name' => __( 'Articles', 'sv-seo' ), 'url' => home_url( '/articles/' ) );
			$trail[] = array( 'name' => $term instanceof \WP_Term ? $term->name : wp_strip_all_tags( get_the_archive_title() ), 'url' => '' );
			return (array) apply_filters( 'sv_seo_breadcrumbs_trail', $trail );
		}
		if ( is_singular( 'post' ) && ( $post = get_queried_object() ) instanceof \WP_Post ) {
			$trail[] = array( 'name' => __( 'Articles', 'sv-seo' ), 'url' => home_url( '/articles/' ) );
			$cats = get_the_category( $post->ID );
			$primary = null;
			foreach ( array( 'ai-productivity', 'career-guides', 'data-analytics', 'company-news' ) as $slug ) {
				foreach ( (array) $cats as $cat ) {
					if ( $slug === $cat->slug ) { $primary = $cat; break 2; }
				}
			}
			if ( null === $primary && ! empty( $cats ) ) { $primary = $cats[0]; }
			if ( $primary ) {
				$trail[] = array( 'name' => $primary->name, 'url' => (string) get_category_link( $primary ) );
			}
			$trail[] = array( 'name' => get_the_title( $post ), 'url' => '' );
			return (array) apply_filters( 'sv_seo_breadcrumbs_trail', $trail );
		}
		if ( is_singular() && ( $post = get_queried_object() ) instanceof \WP_Post ) {
			$course_id = 0;
			// Lesson -> parent course (defensive: _sv_course_id meta or post_parent).
			if ( 'sv_lesson' === $post->post_type ) {
				$course_id = (int) get_post_meta( $post->ID, '_sv_course_id', true ) ?: (int) $post->post_parent;
				if ( $course_id > 0 && 'publish' === get_post_status( $course_id ) ) {
					$trail[] = array( 'name' => get_the_title( $course_id ), 'url' => (string) get_permalink( $course_id ) );
				}
			}
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor_id ) {
				if ( $ancestor_id !== $course_id ) {
					$trail[] = array( 'name' => get_the_title( $ancestor_id ), 'url' => (string) get_permalink( $ancestor_id ) );
				}
			}
			$type = get_post_type_object( $post->post_type );
			if ( $type && ! empty( $type->has_archive ) && 0 === $post->post_parent && 'post' !== $post->post_type && ( $link = get_post_type_archive_link( $post->post_type ) ) ) {
				$trail[] = array( 'name' => $type->labels->name, 'url' => $link );
			}
			$trail[] = array( 'name' => get_the_title( $post ), 'url' => '' );
		} elseif ( is_archive() ) {
			$trail[] = array( 'name' => wp_strip_all_tags( get_the_archive_title() ), 'url' => '' );
		} elseif ( is_search() ) {
			$trail[] = array( 'name' => __( 'Search results', 'sv-seo' ), 'url' => '' );
		} elseif ( is_404() ) {
			$trail[] = array( 'name' => __( 'Page not found', 'sv-seo' ), 'url' => '' );
		}
		return (array) apply_filters( 'sv_seo_breadcrumbs_trail', $trail );
	}

	/** Visible breadcrumbs HTML ('' when disabled or only "Home" applies). @param array{separator?:string} $args */
	public static function render( array $args = array() ): string {
		if ( ! settings( 'enable_breadcrumbs' ) || count( $trail = self::trail() ) < 2 ) {
			return '';
		}
		$sep   = isset( $args['separator'] ) ? (string) $args['separator'] : '›';
		$items = '';
		foreach ( $trail as $i => $item ) {
			$is_last = ( $i === count( $trail ) - 1 );
			$items  .= '<li>' . ( ! $is_last && '' !== $item['url'] ? '<a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['name'] ) . '</a>' : '<span aria-current="page">' . esc_html( $item['name'] ) . '</span>' );
			$items  .= $is_last ? '</li>' : ' <span aria-hidden="true">' . esc_html( $sep ) . '</span></li>';
		}
		return '<nav class="sv-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'sv-seo' ) . '"><ol>' . $items . '</ol></nav>';
	}

	/** BreadcrumbList schema node for the current view, or null. */
	public static function schema(): ?array {
		if ( count( $trail = self::trail() ) < 2 ) {
			return null;
		}
		$elements = array();
		foreach ( $trail as $i => $item ) {
			$el = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => $item['name'] );
			if ( '' !== ( $url = '' !== $item['url'] ? $item['url'] : Output::canonical() ) ) {
				$el['item'] = $url;
			}
			$elements[] = $el;
		}
		return array( '@type' => 'BreadcrumbList', 'itemListElement' => $elements );
	}
}
