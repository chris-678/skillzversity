<?php
/** Frontend head output: title, description, canonical, robots, Open Graph. Title via document_title_parts (core title-tag stays intact). @package Skillzversity\Seo */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

final class Output {
	public static function init(): void {
		add_filter( 'document_title_parts', array( self::class, 'title_parts' ), 20 );
		add_filter( 'document_title_separator', array( self::class, 'title_separator' ) );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_action( 'wp_head', array( self::class, 'head' ), 5 );
	}

	/** @param array<string,string> $parts @return array<string,string> */
	public static function title_parts( array $parts ): array {
		$title = self::raw_title();
		if ( '' === $title ) {
			return $parts;
		}
		if ( is_front_page() ) {
			// Front page: override is the full title; otherwise "Site | Tagline" (never "Site | Site").
			$override = trim( (string) settings( 'home_title' ) );
			$tagline  = get_bloginfo( 'description' );
			$built    = '' !== $override ? $override : get_bloginfo( 'name' ) . ( '' !== $tagline ? ' ' . (string) settings( 'title_separator' ) . ' ' . $tagline : '' );
		} else {
			// Rebuild one "title" part from the template so %sep%/%sitename% are honoured.
			$built = strtr( (string) settings( 'title_template' ), array( '%title%' => $title, '%sitename%' => get_bloginfo( 'name' ), '%sep%' => (string) settings( 'title_separator' ) ) );
		}
		/** Filter: sv_seo_title — built title ($built), raw title ($title). */
		$parts['title'] = (string) apply_filters( 'sv_seo_title', trim( $built ), $title );
		unset( $parts['site'], $parts['tagline'] );
		if ( ! empty( $parts['page'] ) ) {
			$parts['title'] .= ' ' . (string) settings( 'title_separator' ) . ' ' . $parts['page'];
			unset( $parts['page'] );
		}
		return $parts;
	}

	public static function title_separator(): string {
		return (string) settings( 'title_separator' );
	}

	/**
	 * Title for LMS virtual routes (/learn/, /quiz/, /certificate/).
	 * These match no queried post, so without this they fell through to
	 * the blog-home title ("Articles & Career Guides") — QA-09/J2-8.
	 * Returns '' when the current view is not an LMS virtual route.
	 */
	private static function lms_route_title(): string {
		if ( get_query_var( 'sv_certificate_page' ) ) {
			return __( 'Certificate Verification', 'sv-seo' );
		}
		if ( get_query_var( 'sv_quiz_page' ) ) {
			$quiz = get_page_by_path( sanitize_title( (string) get_query_var( 'sv_quiz_slug' ) ), OBJECT, 'sv_quiz' );
			return $quiz ? get_the_title( $quiz ) : __( 'Quiz', 'sv-seo' );
		}
		if ( get_query_var( 'sv_learn' ) ) {
			$course = get_page_by_path( sanitize_title( (string) get_query_var( 'sv_course_slug' ) ), OBJECT, 'sv_course' );
			if ( ! $course ) {
				return __( 'Course Lessons', 'sv-seo' );
			}
			/* translators: %s: course title */
			$title = sprintf( __( '%s — Lesson', 'sv-seo' ), get_the_title( $course ) );
			$item_id = isset( $_GET['item'] ) ? absint( $_GET['item'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation param.
			if ( $item_id ) {
				$item_title = get_the_title( $item_id );
				if ( '' !== $item_title ) {
					$title = get_the_title( $course ) . ' — ' . $item_title;
				}
			}
			return $title;
		}
		return '';
	}

	private static function is_lms_route(): bool {
		return (bool) ( get_query_var( 'sv_certificate_page' ) || get_query_var( 'sv_learn' ) || get_query_var( 'sv_quiz_page' ) );
	}

	/** Raw title for the current view (meta override wins on singular views). */
	public static function raw_title(): string {
		if ( is_404() ) {
			return __( 'Page Not Found', 'sv-seo' );
		}
		$lms_title = self::lms_route_title();
		if ( '' !== $lms_title ) {
			return $lms_title;
		}
		if ( is_front_page() ) {
			$home = trim( (string) settings( 'home_title' ) );
			return '' !== $home ? $home : get_bloginfo( 'name' );
		}
		if ( self::is_blog_home() ) {
			$id       = self::posts_page_id();
			$override = $id ? trim( (string) get_post_meta( $id, META_TITLE, true ) ) : '';
			if ( '' !== $override ) {
				return $override;
			}
			$title = $id ? trim( (string) get_the_title( $id ) ) : '';
			return '' !== $title ? $title : __( 'Articles & Career Guides', 'sv-seo' );
		}
		if ( is_singular() ) {
			$id       = get_queried_object_id();
			$override = $id ? trim( (string) get_post_meta( $id, META_TITLE, true ) ) : '';
			return '' !== $override ? $override : get_the_title( $id );
		}
		if ( is_post_type_archive( 'sv_course' ) ) {
			$title = trim( (string) settings( 'courses_title' ) );
			return '' !== $title ? $title : __( 'Online Data Analytics & AI Courses', 'sv-seo' );
		}
		if ( is_archive() ) {
			if ( is_tax() || is_category() || is_tag() ) {
				$term = get_queried_object();
				if ( $term instanceof \WP_Term ) {
					return $term->name;
				}
			}
			$title = wp_strip_all_tags( get_the_archive_title() );
			$title = preg_replace( '/^[^:]+:\s*/', '', $title ) ?? $title;
			return trim( $title );
		}
		if ( is_search() ) {
			/* translators: %s: search query */
			return sprintf( __( 'Search results for: %s', 'sv-seo' ), get_search_query() );
		}
		return get_bloginfo( 'name' );
	}

	/** Meta description for the current view. Filter: sv_seo_description. */
	public static function description(): string {
		$desc = '';
		if ( get_query_var( 'sv_certificate_page' ) ) {
			$desc = __( 'Verify a Skillzversity certificate of completion by its certificate code.', 'sv-seo' );
		} elseif ( get_query_var( 'sv_learn' ) || get_query_var( 'sv_quiz_page' ) ) {
			$desc = __( 'Your Skillzversity learning player: lessons, quizzes and progress for this course.', 'sv-seo' );
		} elseif ( is_front_page() ) {
			$desc = trim( (string) settings( 'home_description' ) ) ?: get_bloginfo( 'description' );
		} elseif ( self::is_blog_home() ) {
			$id   = self::posts_page_id();
			$desc = $id ? trim( (string) get_post_meta( $id, META_DESC, true ) ) : '';
			if ( '' === $desc ) {
				$desc = __( 'Practical guides on data analytics, Excel, Power BI, SQL, AI productivity and career growth from Skillzversity instructors and team.', 'sv-seo' );
			}
		} elseif ( is_singular() ) {
			$id   = get_queried_object_id();
			$desc = $id ? trim( (string) get_post_meta( $id, META_DESC, true ) ) : '';
			if ( '' === $desc && $id && is_singular( 'product' ) ) {
				$course_id = self::linked_course_id_for_product( $id );
				if ( $course_id > 0 ) {
					$desc = trim( (string) get_post_meta( $course_id, META_DESC, true ) );
				}
			}
			if ( '' === $desc && $id && ( $post = get_post( $id ) ) instanceof \WP_Post ) {
				$source = '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;
				$desc   = self::trim_chars( self::clean_text_source( $source ), 155 );
			}
		} elseif ( is_post_type_archive( 'sv_course' ) ) {
			$desc = trim( (string) settings( 'courses_description' ) );
			if ( '' === $desc ) {
				$desc = __( 'Browse project-based online courses in Excel, Power BI, SQL, Python, Tableau and AI productivity, taught by real instructors with certificates.', 'sv-seo' );
			}
		} elseif ( is_archive() ) {
			$desc = self::trim_chars( wp_strip_all_tags( get_the_archive_description() ), 155 );
			if ( '' === $desc ) {
				$desc = self::trim_chars( sprintf( __( 'Explore Skillzversity resources on %s: practical lessons, guides and courses to build job-ready data and AI skills.', 'sv-seo' ), self::raw_title() ), 155 );
			}
		}
		return trim( (string) apply_filters( 'sv_seo_description', self::clean_text_source( $desc, false ) ) );
	}

	/** Canonical URL for the current view. Filter: sv_seo_canonical. */
	public static function canonical(): string {
		$url = '';
		if ( get_query_var( 'sv_certificate_page' ) ) {
			$code = sanitize_text_field( (string) get_query_var( 'sv_cert_code' ) );
			$url = '' !== $code ? home_url( '/certificate/' . rawurlencode( $code ) . '/' ) : home_url( '/certificate/' );
		} elseif ( get_query_var( 'sv_learn' ) ) {
			$url = home_url( '/learn/' . sanitize_title( (string) get_query_var( 'sv_course_slug' ) ) . '/' );
		} elseif ( is_front_page() ) {
			$url = home_url( '/' );
		} elseif ( self::is_blog_home() ) {
			$url = get_pagenum_link( max( 1, (int) get_query_var( 'paged' ) ) );
		} elseif ( is_singular() ) {
			$id  = get_queried_object_id();
			$url = (string) get_permalink( $id );
			if ( is_singular( 'product' ) ) {
				$course_id = self::linked_course_id_for_product( $id );
				if ( $course_id > 0 ) {
					$url = (string) get_permalink( $course_id );
				}
			} elseif ( is_page() ) {
				$slug = (string) get_post_field( 'post_name', $id );
				if ( 'marketplace' === $slug ) {
					$url = self::courses_archive_url();
				} elseif ( 'about-us-2' === $slug ) {
					$about = get_page_by_path( 'about-us' );
					if ( $about instanceof \WP_Post ) {
						$url = (string) get_permalink( $about );
					}
				}
			}
		} elseif ( is_archive() || is_search() ) {
			$url = get_pagenum_link( max( 1, (int) get_query_var( 'paged' ) ) );
		}
		return (string) apply_filters( 'sv_seo_canonical', $url );
	}

	/** @param array<string,bool|string> $robots @return array<string,bool|string> Filter: sv_seo_robots. */
	public static function robots( array $robots ): array {
		$noindex = false;
		if ( get_query_var( 'sv_learn' ) || get_query_var( 'sv_quiz_page' ) ) {
			$noindex = true; // Logged-in learning player, not a landing page.
		} elseif ( is_search() || is_404() ) {
			$noindex = true;
		} elseif ( is_front_page() || self::is_blog_home() || is_post_type_archive( 'sv_course' ) ) {
			$noindex = false;
		} elseif ( is_singular() ) {
			$id      = get_queried_object_id();
			$noindex = (bool) get_post_meta( $id, META_NOINDEX, true );
			if ( is_singular( 'product' ) ) {
				$noindex = true;
			}
			if ( is_page() && in_array( (string) get_post_field( 'post_name', $id ), self::noindex_page_slugs(), true ) ) {
				$noindex = true;
			}
		} elseif ( is_post_type_archive( 'product' ) ) {
			$noindex = true;
		} elseif ( is_category() && self::is_article_category() ) {
			// Curated Articles categories are indexable landing pages.
			$noindex = false;
		} elseif ( is_tax() || is_category() || is_tag() || is_date() || is_author() ) {
			$noindex = (bool) settings( 'noindex_archives' );
		} elseif ( is_archive() ) {
			$noindex = (bool) settings( 'noindex_archives' );
		}
		if ( $noindex ) {
			$robots['noindex'] = true;
			unset( $robots['index'] );
		}
		return (array) apply_filters( 'sv_seo_robots', $robots );
	}

	/** OG image: per-post override > featured image > site default. Filter: sv_seo_og_image. */
	public static function og_image(): string {
		$image = '';
		if ( is_singular() && ( $id = get_queried_object_id() ) ) {
			$image = trim( (string) get_post_meta( $id, META_OG, true ) );
			if ( '' === $image && has_post_thumbnail( $id ) ) {
				$image = (string) get_the_post_thumbnail_url( $id, 'full' );
			}
		}
		if ( '' === $image ) {
			$image = trim( (string) settings( 'default_og_image' ) );
		}
		return (string) apply_filters( 'sv_seo_og_image', $image );
	}

	public static function head(): void {
		$title = trim( wp_get_document_title() );
		$desc  = self::description();
		$canon = self::canonical();
		$image = self::og_image();
		$url   = '' !== $canon ? $canon : home_url( '/' );
			$image_alt = self::og_image_alt( $image );

		$meta = array( 'name' => array(), 'property' => array() );
		if ( '' !== $desc ) {
			$meta['name']['description'] = $desc;
		}
		$meta['property'] = array(
			'og:title'     => $title,
			'og:type'      => is_singular( 'post' ) ? 'article' : 'website',
			'og:url'       => $url,
			'og:site_name' => get_bloginfo( 'name' ),
			'og:locale'    => get_locale(),
		);
		if ( '' !== $desc ) {
			$meta['property']['og:description'] = $desc;
		}
		if ( '' !== $image ) {
			$meta['property']['og:image']     = $image;
			$meta['property']['og:image:alt'] = $image_alt;
		}
		if ( is_singular( 'post' ) ) {
			$id = get_queried_object_id();
			$meta['property']['article:published_time'] = get_the_date( 'c', $id );
			$meta['property']['article:modified_time']  = get_the_modified_date( 'c', $id );
		}
		$meta['name']['twitter:card']  = '' !== $image ? 'summary_large_image' : 'summary';
		$meta['name']['twitter:title'] = $title;
		if ( '' !== $desc ) {
			$meta['name']['twitter:description'] = $desc;
		}
		if ( '' !== $image ) {
			$meta['name']['twitter:image']     = $image;
			$meta['name']['twitter:image:alt'] = $image_alt;
		}
		$handle = trim( (string) settings( 'twitter_site' ) );
		if ( '' !== $handle ) {
			$meta['name']['twitter:site'] = $handle;
		}

		if ( '' !== $canon ) {
			printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $canon ) );
		}
		foreach ( $meta as $attr => $tags ) {
			foreach ( $tags as $key => $value ) {
				$is_url = str_ends_with( $key, ':url' ) || str_ends_with( $key, ':image' );
				printf( '<meta %s="%s" content="%s" />' . "\n", esc_attr( $attr ), esc_attr( $key ), $is_url ? esc_url( $value ) : esc_attr( $value ) );
			}
		}
	}

	/** Curated Articles categories (indexable). */
	private static function is_article_category(): bool {
		$term = get_queried_object();
		return $term instanceof \WP_Term && in_array( $term->slug, array( 'career-guides', 'data-analytics', 'ai-productivity', 'company-news' ), true );
	}

	private static function posts_page_id(): int {
		return (int) get_option( 'page_for_posts' );
	}

	private static function is_blog_home(): bool {
		return is_home() && ! is_front_page();
	}

	private static function courses_archive_url(): string {
		$url = get_post_type_archive_link( 'sv_course' );
		return $url ? (string) $url : home_url( '/courses/' );
	}

	/** @return string[] */
	private static function noindex_page_slugs(): array {
		return array( 'cart', 'checkout', 'dashboard', 'login', 'register', 'learn', 'settings', 'my-account', 'tutor-login', 'tutor-login-2', 'student-registration', 'instructor-registration', 'hilltop-registration', 'tutor-certificate', 'members', 'activity', 'shop', 'subscription', 'membership-pricing', 'our-team' );
	}

	private static function linked_course_id_for_product( int $product_id ): int {
		static $cache = array();
		if ( isset( $cache[ $product_id ] ) ) {
			return $cache[ $product_id ];
		}
		$ids = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( array( 'key' => '_sv_product_id', 'value' => (string) $product_id, 'compare' => '=' ) ),
		) );
		$cache[ $product_id ] = ! empty( $ids ) ? (int) $ids[0] : 0;
		return $cache[ $product_id ];
	}

	private static function og_image_alt( string $image ): string {
		if ( '' === $image ) {
			return '';
		}
		if ( is_front_page() ) {
			return get_bloginfo( 'name' ) . ' online data analytics and AI courses';
		}
		if ( is_singular() && ( $id = get_queried_object_id() ) ) {
			$thumb_id = (int) get_post_thumbnail_id( $id );
			if ( $thumb_id > 0 ) {
				$alt = trim( (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) );
				if ( '' !== $alt ) {
					return $alt;
				}
			}
			$title = trim( (string) get_the_title( $id ) );
			if ( '' !== $title ) {
				return html_entity_decode( $title, ENT_QUOTES, 'UTF-8' );
			}
		}
		return (string) apply_filters( 'sv_seo_og_image_alt', get_bloginfo( 'name' ), $image );
	}

	private static function clean_text_source( string $text, bool $strip_markup = true ): string {
		if ( $strip_markup ) {
			$text = wp_strip_all_tags( strip_shortcodes( $text ) );
		}
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/\[[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', ' ', $text ) ?? $text;
		$text = preg_replace( '/\s+/', ' ', trim( $text ) ) ?? '';
		$text = preg_replace( '/^(about course|about this course)\b[:\s-]*/i', '', $text ) ?? $text;
		return trim( $text );
	}

	private static function trim_chars( string $text, int $max ): string {
		$text = preg_replace( '/\s+/', ' ', trim( $text ) ) ?? '';
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max );
		$pos = mb_strrpos( $cut, ' ' );
		return rtrim( false !== $pos ? mb_substr( $cut, 0, $pos ) : $cut ) . '…';
	}
}
