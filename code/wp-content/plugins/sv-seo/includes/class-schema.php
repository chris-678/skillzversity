<?php
/** JSON-LD schema: Organization + WebSite (home), Course (sv_course), BreadcrumbList. @package Skillzversity\Seo */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

final class Schema {
	public static function init(): void {
		add_action( 'wp_head', array( self::class, 'output' ), 20 );
	}

	public static function output(): void {
		if ( ! settings( 'enable_schema' ) ) {
			return;
		}
		$graph = array();
		if ( is_front_page() || is_home() ) {
			$graph[] = self::organization();
			$graph[] = self::website();
		}
		if ( is_singular( 'sv_course' ) && null !== ( $course = self::course( get_queried_object_id() ) ) ) {
			$graph[] = $course;
		}
		if ( is_singular( 'post' ) && ! (bool) get_post_meta( get_queried_object_id(), META_NOINDEX, true ) ) {
				$graph[] = self::article( get_queried_object_id() );
			}
			if ( null !== ( $crumbs = Breadcrumbs::schema() ) ) {
			$graph[] = $crumbs;
		}
		if ( array() === $graph ) {
			return;
		}
		/** Filter: sv_seo_schema — list of schema nodes (without @context). */
		$graph = (array) apply_filters( 'sv_seo_schema', $graph );
		$json  = wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => array_values( $graph ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false !== $json ) {
			echo '<script type="application/ld+json">' . $json . '</script>' . "\n"; // phpcs:ignore -- JSON-encoded.
		}
	}

	private static function organization(): array {
		$name = trim( (string) settings( 'org_name' ) );
		$org  = array( '@type' => 'Organization', '@id' => home_url( '/#organization' ), 'name' => '' !== $name ? $name : get_bloginfo( 'name' ), 'url' => home_url( '/' ) );
		$logo = trim( (string) settings( 'org_logo' ) );
		if ( '' === $logo && ( $logo_id = (int) get_theme_mod( 'custom_logo' ) ) > 0 ) {
			$logo = (string) wp_get_attachment_image_url( $logo_id, 'full' );
		}
		if ( '' !== $logo ) {
			$org['logo'] = $logo;
		}
		$org_desc = trim( (string) settings( 'home_description' ) );
			if ( '' !== $org_desc ) {
				$org['description'] = $org_desc;
			}
			$org_email = trim( (string) settings( 'org_email' ) );
			if ( '' !== $org_email ) {
				$org['email']        = $org_email;
				$org['contactPoint'] = array( '@type' => 'ContactPoint', 'email' => $org_email, 'contactType' => 'customer support' );
			}
			$same_as = array();
		foreach ( array( 'social_facebook', 'social_twitter', 'social_linkedin', 'social_youtube', 'social_instagram', 'social_telegram', 'social_discord' ) as $k ) {
			if ( '' !== ( $url = trim( (string) settings( $k ) ) ) ) {
				$same_as[] = $url;
			}
		}
		if ( array() !== $same_as ) {
			$org['sameAs'] = $same_as;
		}
		return $org;
	}

	private static function website(): array {
		return array(
			'@type' => 'WebSite', '@id' => home_url( '/#website' ), 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ),
			'publisher' => array( '@id' => home_url( '/#organization' ) ),
			'potentialAction' => array(
				'@type' => 'SearchAction',
				'target' => array( '@type' => 'EntryPoint', 'urlTemplate' => home_url( '/?s={search_term_string}' ) ),
				'query-input' => 'required name=search_term_string',
			),
		);
	}

	/** Course schema for an sv_course post. Reads _sv_price/_sv_currency defensively. */
	private static function course( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$desc = self::clean_schema_text( trim( (string) get_post_meta( $post_id, META_DESC, true ) ), false );
			if ( '' === $desc ) {
				$source = '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;
				$desc   = wp_trim_words( self::clean_schema_text( $source ), 40, '…' );
			}
			$course = array(
			'@type' => 'Course', '@id' => get_permalink( $post_id ) . '#course', 'name' => self::clean_schema_text( get_the_title( $post_id ), false ),
			'description' => $desc, 'url' => (string) get_permalink( $post_id ),
			'provider' => array( '@type' => 'Organization', 'name' => trim( (string) settings( 'org_name' ) ) ?: get_bloginfo( 'name' ), 'url' => home_url( '/' ) ),
		);
		if ( '' !== ( $image = Output::og_image() ) ) {
			$course['image'] = $image;
		}
		$course['inLanguage'] = str_replace( '_', '-', get_locale() );
			$level = trim( (string) get_post_meta( $post_id, '_sv_level', true ) );
			if ( '' !== $level ) {
				$course['educationalLevel'] = self::level_label( $level );
			}
			$teaches = self::course_teaches( $post_id );
			if ( array() !== $teaches ) {
				$course['teaches'] = $teaches;
			}
			$offer = self::course_offer( $post_id );
			if ( null !== $offer ) {
				$course['offers'] = $offer;
			}
			$rating = self::course_rating( $post_id );
			if ( null !== $rating ) {
				$course['aggregateRating'] = $rating;
			}
			$instance = array( '@type' => 'CourseInstance', 'courseMode' => 'online' );
			$instructor = self::course_instructor( $post_id );
			if ( null !== $instructor ) {
				$instance['instructor'] = $instructor;
			}
			$course['hasCourseInstance'] = $instance;
			return $course;
	}
	private static function article( int $post_id ): array {
		$post = get_post( $post_id );
		$desc = self::clean_schema_text( trim( (string) get_post_meta( $post_id, META_DESC, true ) ), false );
		if ( '' === $desc && $post instanceof \WP_Post ) {
			$source = '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;
			$desc   = wp_trim_words( self::clean_schema_text( $source ), 35, '…' );
		}
		$author_name = $post instanceof \WP_Post ? trim( (string) get_the_author_meta( 'display_name', $post->post_author ) ) : '';
		$article = array(
			'@type'            => 'Article',
			'@id'              => get_permalink( $post_id ) . '#article',
			'headline'         => self::clean_schema_text( get_the_title( $post_id ), false ),
			'description'      => $desc,
			'url'              => (string) get_permalink( $post_id ),
			'mainEntityOfPage' => (string) get_permalink( $post_id ),
			'datePublished'    => get_the_date( 'c', $post_id ),
			'dateModified'     => get_the_modified_date( 'c', $post_id ),
			'author'           => array( '@type' => 'Person', 'name' => '' !== $author_name ? $author_name : get_bloginfo( 'name' ) ),
			'publisher'        => array( '@id' => home_url( '/#organization' ) ),
		);
		if ( has_post_thumbnail( $post_id ) ) {
			$article['image'] = (string) get_the_post_thumbnail_url( $post_id, 'full' );
		}
		return $article;
	}

	private static function clean_schema_text( string $text, bool $strip_markup = true ): string {
		if ( $strip_markup ) {
			$text = wp_strip_all_tags( strip_shortcodes( $text ) );
		}
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/\[[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', ' ', $text ) ?? $text;
		$text = preg_replace( '/\s+/', ' ', trim( $text ) ) ?? '';
		$text = preg_replace( '/^(about course|about this course)\b[:\s-]*/i', '', $text ) ?? $text;
		return trim( $text );
	}

	private static function level_label( string $level ): string {
		$map = array( 'all_levels' => 'All levels', 'beginner' => 'Beginner', 'intermediate' => 'Intermediate', 'advanced' => 'Advanced' );
		return $map[ $level ] ?? ucwords( str_replace( array( '_', '-' ), ' ', $level ) );
	}

	/** @return string[] */
	private static function course_teaches( int $post_id ): array {
		$raw  = get_post_meta( $post_id, '_sv_curriculum', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $topic ) {
			if ( is_array( $topic ) && ! empty( $topic['title'] ) ) {
				$title = self::clean_schema_text( (string) $topic['title'], false );
				if ( '' !== $title ) {
					$out[] = $title;
				}
			}
			if ( count( $out ) >= 8 ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function course_instructor( int $post_id ): ?array {
		$user_id = (int) get_post_meta( $post_id, '_sv_instructor_id', true );
		if ( $user_id <= 0 ) {
			return null;
		}
		$user = get_userdata( $user_id );
		return $user ? array( '@type' => 'Person', 'name' => $user->display_name ) : null;
	}

	private static function course_rating( int $post_id ): ?array {
		$average = 0.0;
		$count   = 0;
		if ( class_exists( '\SV_P2_Reviews' ) ) {
			$agg     = \SV_P2_Reviews::aggregate( $post_id );
			$average = (float) ( $agg['average'] ?? 0 );
			$count   = (int) ( $agg['count'] ?? 0 );
		}
		if ( $count <= 0 ) {
			$average = (float) get_post_meta( $post_id, '_sv_rating', true );
			$count   = (int) get_post_meta( $post_id, '_sv_rating_count', true );
		}
		if ( $count <= 0 || $average <= 0 ) {
			return null;
		}
		return array( '@type' => 'AggregateRating', 'ratingValue' => round( $average, 1 ), 'reviewCount' => $count, 'bestRating' => 5, 'worstRating' => 1 );
	}

	private static function course_offer( int $post_id ): ?array {
		$product_id = (int) get_post_meta( $post_id, '_sv_product_id', true );
		$price      = null;
		$currency   = 'USD';
		$available  = true;
		if ( $product_id > 0 && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$price     = $product->get_price();
				$currency  = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
				$available = $product->is_purchasable() && $product->is_in_stock();
			}
		}
		if ( null === $price || '' === $price ) {
			$price    = get_post_meta( $post_id, '_sv_price', true );
			$currency = strtoupper( trim( (string) get_post_meta( $post_id, '_sv_currency', true ) ) ) ?: 'USD';
		}
		if ( ! is_numeric( $price ) ) {
			return null;
		}
		return array(
			'@type'         => 'Offer',
			'price'         => number_format( (float) $price, 2, '.', '' ),
			'priceCurrency' => 3 === strlen( $currency ) ? $currency : 'USD',
			'availability'  => $available ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
			'url'           => (string) get_permalink( $post_id ),
		);
	}

}
