<?php
/** XML sitemap at /sitemap.xml (transient-cached 12h) + robots.txt line. @package Skillzversity\Seo */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

final class Sitemap {
	public const TRANSIENT = 'sv_seo_sitemap_xml';
	private const QUERY_VAR = 'sv_sitemap';

	public static function init(): void {
		add_action( 'init', array( self::class, 'add_rewrite_rule' ) );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
		// Core sitemaps would hijack /sitemap.xml with a canonical redirect; ours replaces them.
		add_filter( 'wp_sitemaps_enabled', array( self::class, 'disable_core_sitemaps' ) );
		add_filter( 'redirect_canonical', array( self::class, 'block_canonical_redirect' ), 10, 2 );
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 10, 2 );
		add_action( 'update_option_' . OPTION_KEY, array( self::class, 'on_settings_update' ), 10, 2 );
		add_action( 'save_post', array( self::class, 'invalidate' ) ); // Keep the cache fresh.
		add_action( 'deleted_post', array( self::class, 'invalidate' ) );
		add_action( 'transition_post_status', array( self::class, 'invalidate' ) );
	}

	public static function add_rewrite_rule(): void {
		if ( settings( 'enable_sitemap' ) ) {
			add_rewrite_rule( '^sitemap\.xml$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
		}
	}

	/** Disable core XML sitemaps while ours is enabled. */
	public static function disable_core_sitemaps( bool $enabled ): bool {
		return settings( 'enable_sitemap' ) ? false : $enabled;
	}

	/** Never canonical-redirect our sitemap request. */
	public static function block_canonical_redirect( mixed $redirect_url, string $requested_url ): mixed {
		if ( '1' === (string) get_query_var( self::QUERY_VAR ) ) {
			return false;
		}
		return $redirect_url;
	}

	/** Toggling the sitemap setting must flush rewrites so the rule (de)registers. */
	public static function on_settings_update( mixed $old, mixed $new ): void {
		if ( ! empty( $new['enable_sitemap'] ) ) {
			add_rewrite_rule( '^sitemap\.xml$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
		}
		flush_rewrite_rules();
		self::invalidate();
	}

	/** @param string[] $vars @return string[] */
	public static function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public static function invalidate(): void {
		delete_transient( self::TRANSIENT );
	}

	public static function serve(): void {
		if ( ! settings( 'enable_sitemap' ) || '1' !== (string) get_query_var( self::QUERY_VAR ) ) {
			return;
		}
		$xml = get_transient( self::TRANSIENT );
		if ( ! is_string( $xml ) || '' === $xml ) {
			$xml = self::build();
			set_transient( self::TRANSIENT, $xml, 12 * HOUR_IN_SECONDS );
		}
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow', true );
		echo $xml; // phpcs:ignore -- built with esc_url/esc_html below.
		exit;
	}

	/** Post types in the sitemap. Filter: sv_seo_sitemap_post_types. @return string[] */
	private static function post_types(): array {
		$types = (array) apply_filters( 'sv_seo_sitemap_post_types', array( 'post', 'page', 'sv_course', 'sv_lesson' ) );
		return array_values( array_filter( $types, static function ( $t ): bool {
			$obj = get_post_type_object( (string) $t );
			return null !== $obj && ! empty( $obj->public );
		} ) );
	}

	private static function build(): string {
		$urls = array();
		$seen = array();
		$add  = function ( string $loc, string $lastmod, string $priority, int $post_id = 0 ) use ( &$urls, &$seen ): void {
			$loc = esc_url( $loc );
			if ( '' === $loc || isset( $seen[ $loc ] ) ) {
				return;
			}
			$seen[ $loc ] = true;
			$images = array();
			if ( $post_id > 0 ) {
				$thumb = get_post_thumbnail_id( $post_id );
				if ( $thumb ) { $images[] = array( 'loc' => (string) wp_get_attachment_url( $thumb ), 'title' => (string) get_the_title( $thumb ) ); }
				$attached = get_attached_media( 'image', $post_id );
				foreach ( $attached as $att ) { if ( (int) $att->ID !== (int) $thumb ) { $images[] = array( 'loc' => (string) wp_get_attachment_url( $att->ID ), 'title' => (string) get_the_title( $att->ID ) ); } }
			}
			$urls[]       = array( 'loc' => $loc, 'lastmod' => $lastmod, 'priority' => $priority, 'images' => $images );
		};

		$front_id   = (int) get_option( 'page_on_front' );
		$home_mod   = $front_id > 0 ? (string) get_post_modified_time( 'c', true, $front_id ) : '';
		$limit      = max( 1, (int) apply_filters( 'sv_seo_sitemap_limit', 5000 ) );
		$course_ids = get_posts( array(
			'post_type' => 'sv_course', 'post_status' => 'publish', 'posts_per_page' => $limit,
			'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true, 'ignore_sticky_posts' => true, 'fields' => 'ids',
		) );
		$course_ids = array_values( array_filter( array_map( 'intval', (array) $course_ids ), static fn( int $id ): bool => ! (bool) get_post_meta( $id, META_NOINDEX, true ) ) );
		$post_ids   = get_posts( array(
			'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => $limit,
			'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true, 'ignore_sticky_posts' => true, 'fields' => 'ids',
		) );
		$post_ids = array_values( array_filter( array_map( 'intval', (array) $post_ids ), static fn( int $id ): bool => ! (bool) get_post_meta( $id, META_NOINDEX, true ) ) );

		$add( home_url( '/' ), $home_mod, '1.0' );
		$courses_url = get_post_type_archive_link( 'sv_course' ) ?: home_url( '/courses/' );
		$add( (string) $courses_url, ! empty( $course_ids ) ? (string) get_post_modified_time( 'c', true, $course_ids[0] ) : '', '0.95' );

		$posts_page_id = (int) get_option( 'page_for_posts' );
		$blog_url      = $posts_page_id > 0 ? (string) get_permalink( $posts_page_id ) : home_url( '/blog/' );
		$add( $blog_url, ! empty( $post_ids ) ? (string) get_post_modified_time( 'c', true, $post_ids[0] ) : '', '0.8' );

		$page_priorities = array(
			'career-tools'         => '0.9',
			'tools/resume-builder' => '0.9',
			'tools/interview-practice' => '0.9',
			'tools/job-tracker' => '0.9',
			'tools/career-agent' => '0.9',
			'tools/portfolio-builder' => '0.9',
			'tools/linkedin-profile-optimizer' => '0.9',
			'about-us'             => '0.8',
			'instructors'          => '0.7',
			'contact'              => '0.8',
			'teach'                => '0.7',
			'terms-and-conditions' => '0.5',
			'privacy-policy'       => '0.5',
		);
		foreach ( $page_priorities as $slug => $priority ) {
			$page = get_page_by_path( $slug );
			if ( $page instanceof \WP_Post && 'publish' === $page->post_status && ! (bool) get_post_meta( $page->ID, META_NOINDEX, true ) ) {
				$add( (string) get_permalink( $page ), (string) get_post_modified_time( 'c', true, $page ), $priority );
			}
		}

		foreach ( array( 'career-guides', 'data-analytics', 'ai-productivity', 'company-news' ) as $cat_slug ) {
			$cat = get_category_by_slug( $cat_slug );
			if ( $cat instanceof \WP_Term ) {
				$add( (string) get_category_link( $cat ), ! empty( $post_ids ) ? (string) get_post_modified_time( 'c', true, $post_ids[0] ) : '', '0.75' );
			}
		}

		foreach ( $course_ids as $id ) {
			$add( (string) get_permalink( $id ), (string) get_post_modified_time( 'c', true, $id ), '0.9', (int) $id );
		}
		foreach ( $post_ids as $id ) {
			$add( (string) get_permalink( $id ), (string) get_post_modified_time( 'c', true, $id ), '0.7', (int) $id );
		}

		foreach ( (array) apply_filters( 'sv_seo_sitemap_extra_urls', array() ) as $extra ) {
			if ( is_array( $extra ) && ! empty( $extra['loc'] ) ) {
				$add( (string) $extra['loc'], (string) ( $extra['lastmod'] ?? '' ), (string) ( $extra['priority'] ?? '0.6' ) );
			}
		}

		$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
		foreach ( $urls as $u ) {
			$out .= "\t<url><loc>" . esc_url( $u['loc'] ) . '</loc>';
			if ( '' !== $u['lastmod'] ) {
				$out .= '<lastmod>' . esc_html( $u['lastmod'] ) . '</lastmod>';
			}
			$out .= '<changefreq>monthly</changefreq><priority>' . esc_html( $u['priority'] ) . '</priority>';
			foreach ( (array) ( $u['images'] ?? array() ) as $img ) { if ( '' !== $img['loc'] ) { $out .= '<image:image><image:loc>' . esc_url( $img['loc'] ) . '</image:loc><image:title>' . esc_html( $img['title'] ) . '</image:title></image:image>'; } }
			$out .= "</url>\n";
		}
		return $out . '</urlset>' . "\n";
	}

	/** Add the sitemap line to the virtual robots.txt. */
	public static function robots_txt( string $output, bool $public ): string {
		return $public && settings( 'enable_sitemap' ) ? $output . "\nSitemap: " . home_url( '/sitemap.xml' ) . "\n" : $output;
	}
}
