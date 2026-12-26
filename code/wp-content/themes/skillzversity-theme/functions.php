<?php
/**
 * Skillzversity theme functions.
 *
 * Pairs with the Skillzversity LMS plugin (post type sv_course,
 * taxonomy sv_course_category, shortcodes [sv_courses] [sv_course]
 * [sv_learn] [sv_dashboard] [sv_instructor]).
 *
 * @package Skillzversity_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SVTHEME_VERSION', '1.0.0' );

/* ---------------------------------------------------------------
 * Theme setup
 * ------------------------------------------------------------- */
function svtheme_setup() {
	load_theme_textdomain( 'skillzversity-theme', get_template_directory() . '/languages' );

	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'automatic-feed-links' );
	add_theme_support(
		'html5',
		array( 'search-form', 'comment-form', 'comment-list', 'gallery', 'caption', 'style', 'script', 'navigation-widgets' )
	);
	add_theme_support(
		'custom-logo',
		array(
			'height'      => 104,
			'width'       => 420,
			'flex-height' => true,
			'flex-width'  => true,
		)
	);
	add_theme_support( 'responsive-embeds' );
	add_theme_support( 'align-wide' );

	register_nav_menus(
		array(
			'primary' => __( 'Primary Menu', 'skillzversity-theme' ),
			'footer'  => __( 'Footer Menu', 'skillzversity-theme' ),
		)
	);

	/* Course card 16:9 and wide hero crops. */
	add_image_size( 'sv-card', 800, 450, true );
	add_image_size( 'sv-hero', 1600, 900, true );
	add_image_size( 'sv-wide', 1600, 800, true );

	/* Declare support so the LMS plugin can detect the theme. */
	add_theme_support( 'skillzversity-lms' );
}
add_action( 'after_setup_theme', 'svtheme_setup' );

function svtheme_widgets_init() {
	register_sidebar(
		array(
			'name'          => __( 'Footer Widgets', 'skillzversity-theme' ),
			'id'            => 'footer-widgets',
			'description'   => __( 'Optional widgets shown above the footer columns.', 'skillzversity-theme' ),
			'before_widget' => '<section id="%1$s" class="widget %2$s">',
			'after_widget'  => '</section>',
			'before_title'  => '<h3 class="widget-title">',
			'after_title'   => '</h3>',
		)
	);
}
add_action( 'widgets_init', 'svtheme_widgets_init' );

/* ---------------------------------------------------------------
 * Assets — one stylesheet, one small deferred script, no jQuery
 * ------------------------------------------------------------- */
function svtheme_enqueue_assets() {
	$dir = get_template_directory();
	$uri = get_template_directory_uri();

	$css_ver = file_exists( $dir . '/style.css' ) ? (string) filemtime( $dir . '/style.css' ) : SVTHEME_VERSION;
	wp_enqueue_style( 'skillzversity-theme', $uri . '/style.css', array(), $css_ver );

	$js_path = $dir . '/assets/js/theme.js';
	$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : SVTHEME_VERSION;
	wp_enqueue_script( 'skillzversity-theme', $uri . '/assets/js/theme.js', array(), $js_ver, true );

	wp_localize_script(
		'skillzversity-theme',
		'svTheme',
		array(
			'newsletterThanks' => __( 'You are on the list. Welcome to Skillzversity!', 'skillzversity-theme' ),
			'noResults'        => __( 'No courses match your search yet.', 'skillzversity-theme' ),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'svtheme_enqueue_assets' );

/** Defer the theme script (WP 6.3+ strategy, with attribute fallback). */
function svtheme_defer_script( $tag, $handle ) {
	if ( 'skillzversity-theme' === $handle && false === strpos( $tag, ' defer' ) ) {
		$tag = str_replace( ' src=', ' defer src=', $tag );
	}
	return $tag;
}
add_filter( 'script_loader_tag', 'svtheme_defer_script', 10, 2 );

/* ---------------------------------------------------------------
 * Dark mode — inline head script prevents a flash of wrong theme
 * ------------------------------------------------------------- */
function svtheme_color_scheme_script() {
	?>
<script>
(function(){try{var t=localStorage.getItem('sv-theme');if(!t){t=window.SV_THEME_DEFAULT||(window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light');}document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme',window.SV_THEME_DEFAULT||'light');}document.documentElement.classList.add('js');})();
</script>
	<?php
}
/* Priority 2: SV_Settings prints window.SV_THEME_DEFAULT at priority 1. */
add_action( 'wp_head', 'svtheme_color_scheme_script', 2 );

function svtheme_body_classes( $classes ) {
	$classes[] = 'skillzversity-theme';
	if ( is_singular( 'sv_course' ) ) {
		$classes[] = 'sv-course-page';
		if ( class_exists( 'SV_Settings' ) ) {
			$layout = sanitize_key( (string) SV_Settings::get( 'course_layout', 'classic' ) );
			$sidebar = sanitize_key( (string) SV_Settings::get( 'course_sidebar', 'right' ) );
			$classes[] = 'sv-layout-' . ( in_array( $layout, array( 'classic', 'modern', 'minimal' ), true ) ? $layout : 'classic' );
			$classes[] = 'sv-sidebar-' . ( in_array( $sidebar, array( 'right', 'left', 'none' ), true ) ? $sidebar : 'right' );
		}
	}
	if ( is_post_type_archive( 'sv_course' ) || is_tax( 'sv_course_category' ) ) {
		$classes[] = 'sv-marketplace';
	}
	return $classes;
}
add_filter( 'body_class', 'svtheme_body_classes' );

/* ---------------------------------------------------------------
 * Performance tidy-up (safe, reversible)
 * ------------------------------------------------------------- */
function svtheme_trim_bloat() {
	/* Emoji detection scripts/styles are dead weight on a modern stack. */
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
	remove_action( 'admin_print_styles', 'print_emoji_styles' );
	remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
	remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
	remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
	add_filter( 'emoji_svg_url', '__return_false' );

	/* Generator tag + oEmbed discovery links. */
	remove_action( 'wp_head', 'wp_generator' );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
	remove_action( 'wp_head', 'wp_oembed_add_host_js' );
}
add_action( 'init', 'svtheme_trim_bloat' );

/* Gutenberg global styles are left in place (content may use
 * blocks); the theme's own tokens above take precedence for all
 * theme and plugin markup, which keeps this safe. */

/** Lazy-load + async-decode content images by default. */
function svtheme_lazy_images( $attr ) {
	if ( empty( $attr['loading'] ) ) {
		$attr['loading'] = 'lazy';
	}
	if ( empty( $attr['decoding'] ) ) {
		$attr['decoding'] = 'async';
	}
	return $attr;
}
add_filter( 'wp_get_attachment_image_attributes', 'svtheme_lazy_images' );

/* ---------------------------------------------------------------
 * Brand helpers
 * ------------------------------------------------------------- */
/** Inline SVG brand mark: overlapping blue circles + orange triangle. */
function svtheme_logo_mark( $class = 'brand-mark' ) {
	$src = get_template_directory_uri() . '/assets/img/logo-mark.png';
	?>
<img class="<?php echo esc_attr( $class ); ?>" src="<?php echo esc_url( $src ); ?>" alt="<?php esc_attr_e( 'Skillzversity logo', 'skillzversity-theme' ); ?>" width="44" height="44" decoding="async">
	<?php
}

/** Official logo lockup (Chris's exact brand files — never typeset the wordmark). */
function svtheme_lockup( $variant = 'light', $class = 'brand-lockup-img' ) {
	// 520px WebP lockups (about 25KB) replace the 1295-1569px PNGs (160-197KB);
	// displayed at most 260px wide, so 520px stays sharp on retina screens.
	$file = 'dark' === $variant ? 'logo-lockup-dark.webp' : 'logo-lockup-light.webp';
	$src  = get_template_directory_uri() . '/assets/img/' . $file;
	$auto = 'auto' === $variant;
	if ( $auto ) {
		$src = get_template_directory_uri() . '/assets/img/logo-lockup-light.webp';
	}
	?>
<img class="<?php echo esc_attr( $class ); ?>" src="<?php echo esc_url( $src ); ?>"<?php if ( $auto ) : ?> data-logo-auto data-logo-light="<?php echo esc_url( get_template_directory_uri() . '/assets/img/logo-lockup-light.webp' ); ?>" data-logo-dark="<?php echo esc_url( get_template_directory_uri() . '/assets/img/logo-lockup-dark.webp' ); ?>" fetchpriority="high"<?php else : ?> loading="lazy"<?php endif; ?> alt="<?php esc_attr_e( 'Skillzversity', 'skillzversity-theme' ); ?>" width="220" height="80" decoding="async">
	<?php if ( $auto ) : ?><script>(function(){var i=document.currentScript.previousElementSibling;if(i&&document.documentElement.getAttribute('data-theme')==='dark'){i.src=i.getAttribute('data-logo-dark');}})();</script><?php endif; ?>
	<?php
}

/** Brand link. $variant: auto (light/dark swap), light, or dark. */
function svtheme_brand( $variant = 'auto' ) {
	?>
<a class="brand" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home" aria-label="<?php esc_attr_e( 'Skillzversity — home', 'skillzversity-theme' ); ?>">
	<?php if ( 'dark' === $variant ) : ?>
		<?php svtheme_lockup( 'dark' ); ?>
	<?php elseif ( 'light' === $variant ) : ?>
		<?php svtheme_lockup( 'light' ); ?>
	<?php else : ?>
		<?php // One img only: the dark variant loads only for dark-mode visitors. ?>
		<?php svtheme_lockup( 'auto', 'brand-lockup-img' ); ?>
	<?php endif; ?>
</a>
	<?php
}

/** Small inline SVG icon set (stroke style, currentColor). */
function svtheme_icon( $name ) {
	$paths = array(
		'search'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/>',
		'sun'      => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
		'moon'     => '<path d="M21 12.8A9 9 0 1 1 11.2 3 7 7 0 0 0 21 12.8Z"/>',
		'menu'     => '<path d="M4 7h16M4 12h16M4 17h16"/>',
		'close'    => '<path d="M6 6l12 12M18 6L6 18"/>',
		'arrow-r'  => '<path d="M5 12h14M13 6l6 6-6 6"/>',
		'arrow-up' => '<path d="M12 19V5M6 11l6-6 6 6"/>',
		'chev-d'   => '<path d="m6 9 6 6 6-6"/>',
		'play'     => '<path d="M8 5.5v13l11-6.5z"/>',
		'check'    => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
		'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'book'     => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20V4a2 2 0 0 0-2-2H6.5A2.5 2.5 0 0 0 4 4.5z"/><path d="M4 19.5A2.5 2.5 0 0 0 6.5 22H20v-5"/>',
		'chart'    => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
		'users'    => '<circle cx="9" cy="8" r="3.5"/><path d="M3 20c.6-3.4 2.9-5 6-5s5.4 1.6 6 5"/><path d="M16 5.2a3.5 3.5 0 0 1 0 5.9M18.5 15.4c1.7.7 2.8 2.1 3.2 4.6"/>',
		'award'    => '<circle cx="12" cy="9" r="5.5"/><path d="m8.8 13.5-2 8 5.2-3 5.2 3-2-8"/>',
		'spark'    => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z"/>',
		'shield'   => '<path d="M12 3l7 3v5c0 4.6-3 8.4-7 10-4-1.6-7-5.4-7-10V6z"/><path d="m9 11.5 2 2 4-4"/>',
		'globe'    => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 3.8 5.7 3.8 9S14.5 18.4 12 21c-2.5-2.6-3.8-5.7-3.8-9S9.5 5.6 12 3Z"/>',
		'file'     => '<path d="M6 2h8l4 4v16H6z"/><path d="M14 2v4h4"/>',
		'help'     => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.3A2.6 2.6 0 0 1 12 7.5c1.4 0 2.5 1 2.5 2.3 0 1.7-2.5 2-2.5 3.7"/><circle cx="12" cy="17.2" r=".6" fill="currentColor"/>',
		'infinity' => '<path d="M18.6 6.6a3.4 3.4 0 0 1 0 6.8c-2.4 0-4.3-2.2-6.6-4.4-2.3 2.2-4.2 4.4-6.6 4.4a3.4 3.4 0 0 1 0-6.8c2.4 0 4.3 2.2 6.6 4.4 2.3-2.2 4.2-4.4 6.6-4.4Z"/>',
		'download' => '<path d="M12 4v11M7 11l5 5 5-5M5 20h14"/>',
		'lock'     => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
		'cart'     => '<path d="M3 4h2l2.4 12.2a1.5 1.5 0 0 0 1.5 1.2h8.9a1.5 1.5 0 0 0 1.5-1.2L21 8H6"/><circle cx="9.5" cy="20.5" r="1.4" fill="currentColor" stroke="none"/><circle cx="17.5" cy="20.5" r="1.4" fill="currentColor" stroke="none"/>',
	);
	if ( ! isset( $paths[ $name ] ) ) {
		return;
	}
	printf(
		'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
		$paths[ $name ] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static icon paths defined above.
	);
}

/* ---------------------------------------------------------------
 * Course data helpers (read plugin meta; degrade gracefully)
 * ------------------------------------------------------------- */
/** Decoded curriculum: array of topics, each with title + lessons. */
function svtheme_curriculum( $course_id ) {
	/* Prefer the LMS plugin API: topics with items[{type,id}]. */
	if ( class_exists( 'SV_CPT' ) ) {
		$topics = SV_CPT::get_curriculum( $course_id );
		if ( is_array( $topics ) && $topics ) {
			$out = array();
			foreach ( $topics as $topic ) {
				$lessons = array();
				foreach ( (array) ( $topic['items'] ?? array() ) as $item ) {
					$item_id = (int) ( $item['id'] ?? 0 );
					if ( ! $item_id ) {
						continue;
					}
					$type = ( ( $item['type'] ?? 'lesson' ) === 'quiz' ) ? 'quiz' : 'lesson';
					$dur  = (int) get_post_meta( $item_id, '_sv_duration', true );
					$lessons[] = array(
						'id'       => $item_id,
						'title'    => get_the_title( $item_id ),
						'type'     => 'quiz' === $type ? 'quiz' : ( get_post_meta( $item_id, '_sv_video_url', true ) ? 'video' : 'text' ),
						'duration' => $dur ? sprintf( __( '%d min', 'skillzversity-theme' ), $dur ) : '',
						'preview'  => (bool) get_post_meta( $item_id, '_sv_is_preview', true ),
					);
				}
				$out[] = array(
					'title'   => $topic['title'] ?? __( 'Course curriculum', 'skillzversity-theme' ),
					'lessons' => $lessons,
				);
			}
			return $out;
		}
	}
	$raw = get_post_meta( $course_id, '_sv_curriculum', true );
	if ( is_string( $raw ) && '' !== $raw ) {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			$raw = $decoded;
		}
	}
	if ( ! is_array( $raw ) ) {
		return array();
	}
	/* Flat lesson list → wrap in a single topic. */
	if ( isset( $raw[0] ) && is_array( $raw[0] ) && ! isset( $raw[0]['lessons'] ) && ! isset( $raw[0]['items'] ) ) {
		return array(
			array(
				'title'   => __( 'Course curriculum', 'skillzversity-theme' ),
				'lessons' => $raw,
			),
		);
	}
	return $raw;
}

function svtheme_lesson_count( $course_id ) {
	if ( class_exists( 'SV_CPT' ) ) {
		$n = SV_CPT::course_item_count( $course_id );
		if ( $n > 0 ) {
			return $n;
		}
	}
	$count = 0;
	foreach ( svtheme_curriculum( $course_id ) as $topic ) {
		if ( ! empty( $topic['lessons'] ) && is_array( $topic['lessons'] ) ) {
			$count += count( $topic['lessons'] );
		}
	}
	if ( 0 === $count ) {
		$meta = (int) get_post_meta( $course_id, '_sv_lesson_count', true );
		$count = $meta > 0 ? $meta : 0;
	}
	return $count;
}

/** Price info: array( 'free' => bool, 'html' => string, 'regular' => string ). */
function svtheme_price_info( $course_id ) {
	$type = get_post_meta( $course_id, '_sv_price_type', true );

	/* Settings: display_price off hides prices; paywall hides paid prices from guests. */
	if ( class_exists( 'SV_Settings' ) ) {
		if ( ! SV_Settings::bool( 'display_price', true ) ) {
			return array( 'free' => 'free' === $type, 'html' => '', 'regular' => '' );
		}
		if ( SV_Settings::bool( 'paywall', false ) && ! is_user_logged_in() && 'free' !== $type ) {
			$login = '<a class="sv-paywall-price" href="' . esc_url( wp_login_url( get_permalink( $course_id ) ) ) . '">' . esc_html__( 'Log in to see price', 'skillzversity-theme' ) . '</a>';
			return array( 'free' => false, 'html' => $login, 'regular' => '' );
		}
	}

	/* WooCommerce product, when linked. */
	$product_id = (int) get_post_meta( $course_id, '_sv_product_id', true );
	if ( $product_id && function_exists( 'wc_get_product' ) ) {
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$price   = $product->get_price();
			$regular = $product->get_regular_price();
			if ( '' === $price || (float) $price <= 0 ) {
				return array( 'free' => true, 'html' => __( 'Free', 'skillzversity-theme' ), 'regular' => '' );
			}
			return array(
				'free'    => false,
				// Current price only; the struck-through regular price is rendered separately.
				'html'    => wc_price( $price ),
				'regular' => ( $regular && (float) $regular > (float) $price ) ? wc_price( $regular ) : '',
			);
		}
	}

	if ( 'free' === $type ) {
		return array( 'free' => true, 'html' => __( 'Free', 'skillzversity-theme' ), 'regular' => '' );
	}

	$price = get_post_meta( $course_id, '_sv_price', true );
	if ( '' !== $price && null !== $price && (float) $price > 0 ) {
		$formatted = function_exists( 'wc_price' ) ? wc_price( $price ) : '$' . number_format_i18n( (float) $price, 2 );
		$regular   = get_post_meta( $course_id, '_sv_regular_price', true );
		return array(
			'free'    => false,
			'html'    => $formatted,
			'regular' => ( $regular && (float) $regular > (float) $price )
				? ( function_exists( 'wc_price' ) ? wc_price( $regular ) : '$' . number_format_i18n( (float) $regular, 2 ) )
				: '',
		);
	}

	/* No price data yet: treat as free rather than inventing a number. */
	return array( 'free' => true, 'html' => __( 'Free', 'skillzversity-theme' ), 'regular' => '' );
}

/** Star rating renderer. Reads _sv_rating / _sv_rating_count meta; hidden when absent. */
function svtheme_stars( $course_id, $show_count = true ) {
	$rating = (float) get_post_meta( $course_id, '_sv_rating', true );
	$count  = (int) get_post_meta( $course_id, '_sv_rating_count', true );
	if ( $rating <= 0 ) {
		return;
	}
	$rating = min( 5, $rating );
	?>
<span class="course-rating">
	<b><?php echo esc_html( number_format_i18n( $rating, 1 ) ); ?></b>
	<span class="stars" role="img" aria-label="<?php echo esc_attr( sprintf( __( 'Rated %s out of 5', 'skillzversity-theme' ), number_format_i18n( $rating, 1 ) ) ); ?>">
		<?php
		for ( $i = 1; $i <= 5; $i++ ) {
			$dim = $i > round( $rating ) ? ' class="dim"' : '';
			echo '<svg' . $dim . ' viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2.6l2.9 5.9 6.5.9-4.7 4.6 1.1 6.5L12 17.4l-5.8 3.1 1.1-6.5L2.6 9.4l6.5-.9z"/></svg>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		?>
	</span>
	<?php if ( $show_count && $count > 0 ) : ?>
	<span>(<?php echo esc_html( sprintf( _n( '%s review', '%s reviews', $count, 'skillzversity-theme' ), number_format_i18n( $count ) ) ); ?>)</span>
	<?php endif; ?>
</span>
	<?php
}

/** Initials avatar fallback when no Gravatar photo is wanted. */
function svtheme_initials( $name ) {
	$parts = preg_split( '/\s+/', trim( (string) $name ) );
	$out   = '';
	foreach ( array_slice( $parts, 0, 2 ) as $part ) {
		$out .= mb_strtoupper( mb_substr( $part, 0, 1 ) );
	}
	return $out ? $out : 'S';
}

/**
 * First name for the header account chip: the user's first name when set,
 * otherwise the first word of the display name (underscores/dots split).
 */
function svtheme_user_first_name( $user ) {
	if ( ! empty( $user->first_name ) ) {
		return $user->first_name;
	}
	$name  = str_replace( array( '_', '.', '-' ), ' ', (string) $user->display_name );
	$parts = preg_split( '/\s+/', trim( $name ) );
	if ( ! empty( $parts[0] ) ) {
		return ucfirst( $parts[0] );
	}
	return $user->user_login;
}

/** Two-letter initials for a user (first + last name, display-name fallback). */
function svtheme_user_initials( $user ) {
	$first = trim( (string) $user->first_name );
	$last  = trim( (string) $user->last_name );
	if ( '' !== $first && '' !== $last ) {
		return mb_strtoupper( mb_substr( $first, 0, 1 ) . mb_substr( $last, 0, 1 ) );
	}
	$name  = str_replace( array( '_', '.', '-' ), ' ', (string) $user->display_name );
	$parts = array_values( array_filter( preg_split( '/\s+/', trim( $name ) ) ) );
	if ( count( $parts ) >= 2 ) {
		return mb_strtoupper( mb_substr( $parts[0], 0, 1 ) . mb_substr( $parts[1], 0, 1 ) );
	}
	if ( '' !== $first || '' !== $last ) {
		return mb_strtoupper( mb_substr( $first . $last, 0, 1 ) );
	}
	if ( ! empty( $parts[0] ) ) {
		return mb_strtoupper( mb_substr( $parts[0], 0, 2 ) );
	}
	return mb_strtoupper( mb_substr( (string) $user->user_login, 0, 2 ) );
}

/**
 * Real avatar URL for a user, or '' when they have no photo.
 * Social/local avatar overrides (pre_get_avatar_data) are honoured as-is;
 * Gravatar existence is checked once and cached, so users without a
 * Gravatar get the initials fallback instead of the mystery-person image.
 */
function svtheme_user_avatar_url( $user, $size = 96 ) {
	$data = get_avatar_data( $user->ID, array( 'size' => $size ) );
	$url  = isset( $data['url'] ) ? (string) $data['url'] : '';
	if ( '' === $url ) {
		return '';
	}
	if ( false === strpos( $url, 'gravatar.com' ) ) {
		return $url; // Social-login import or other local override.
	}
	$hash   = md5( strtolower( trim( (string) $user->user_email ) ) );
	$key    = 'sv_gravatar_' . $hash;
	$cached = get_transient( $key );
	if ( false !== $cached ) {
		return '1' === $cached ? $url : '';
	}
	$resp = wp_remote_head( 'https://secure.gravatar.com/avatar/' . $hash . '?d=404', array( 'timeout' => 2 ) );
	$ok   = ! is_wp_error( $resp ) && 200 === (int) wp_remote_retrieve_response_code( $resp );
	set_transient( $key, $ok ? '1' : '0', $ok ? DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS );
	return $ok ? $url : '';
}

/**
 * Account avatar markup: the user's photo when they have one, otherwise a
 * server-rendered initials circle in brand blue. Sized by CSS context.
 */
function svtheme_account_avatar( $user, $size = 64 ) {
	$url = svtheme_user_avatar_url( $user, $size );
	if ( '' !== $url ) {
		printf(
			'<img class="account-avatar-img" src="%s" width="%d" height="%d" alt="" decoding="async">',
			esc_url( $url ),
			(int) $size,
			(int) $size
		);
		return;
	}
	printf(
		'<span class="account-avatar-initials" aria-hidden="true">%s</span>',
		esc_html( svtheme_user_initials( $user ) )
	);
}

/** Human label for raw level meta (e.g. "all_levels" -> "All levels"). */
function svtheme_level_label( $level ) {
	$key = strtolower( trim( (string) $level ) );
	$map = array(
		'all_levels'   => __( 'All levels', 'skillzversity-theme' ),
		'all levels'   => __( 'All levels', 'skillzversity-theme' ),
		'beginner'     => __( 'Beginner', 'skillzversity-theme' ),
		'intermediate' => __( 'Intermediate', 'skillzversity-theme' ),
		'advanced'     => __( 'Advanced', 'skillzversity-theme' ),
		'expert'       => __( 'Expert', 'skillzversity-theme' ),
	);
	return $map[ $key ] ?? ucwords( str_replace( array( '_', '-' ), ' ', $key ) );
}

/**
 * Course card used across the homepage, marketplace and related rows.
 * Emits data attributes the client-side filter reads.
 */
function svtheme_course_card( $course_id ) {
	$course_id = (int) $course_id;
	$terms     = get_the_terms( $course_id, 'sv_course_category' );
	$term      = ( $terms && ! is_wp_error( $terms ) ) ? $terms[0] : null;
	$level     = get_post_meta( $course_id, '_sv_level', true );
	$lessons   = svtheme_lesson_count( $course_id );
	$duration  = get_post_meta( $course_id, '_sv_duration', true );
	$price     = svtheme_price_info( $course_id );
	$author_id = (int) get_post_field( 'post_author', $course_id );
	$author    = get_the_author_meta( 'display_name', $author_id );
	$cat_slugs = array();
	if ( $terms && ! is_wp_error( $terms ) ) {
		foreach ( $terms as $t ) {
			$cat_slugs[] = $t->slug;
		}
	}
	?>
<article class="course-card" data-title="<?php echo esc_attr( mb_strtolower( get_the_title( $course_id ) ) ); ?>" data-category="<?php echo esc_attr( implode( ' ', $cat_slugs ) ); ?>">
	<a class="course-thumb" href="<?php echo esc_url( get_permalink( $course_id ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'View course: %s', 'skillzversity-theme' ), get_the_title( $course_id ) ) ); ?>">
		<?php if ( has_post_thumbnail( $course_id ) ) : ?>
			<?php echo get_the_post_thumbnail( $course_id, 'sv-card', array( 'loading' => 'lazy', 'decoding' => 'async', 'alt' => sprintf( __( '%s course cover', 'skillzversity-theme' ), get_the_title( $course_id ) ) ) ); ?>
		<?php else : ?>
			<span class="course-thumb-fallback"><?php echo esc_html( svtheme_initials( get_the_title( $course_id ) ) ); ?></span>
		<?php endif; ?>
		<?php if ( $terms && ! is_wp_error( $terms ) ) : ?>
			<span class="thumb-chips">
			<?php foreach ( array_slice( $terms, 0, 2 ) as $t ) : ?>
				<span class="chip thumb-chip"><?php echo esc_html( $t->name ); ?></span>
			<?php endforeach; ?>
			<?php if ( count( $terms ) > 2 ) : ?>
				<span class="chip thumb-chip thumb-more"><?php echo esc_html( sprintf( __( '+%d more', 'skillzversity-theme' ), count( $terms ) - 2 ) ); ?></span>
			<?php endif; ?>
			</span>
		<?php endif; ?>
		<?php if ( $level ) : ?>
			<span class="chip thumb-level"><?php echo esc_html( svtheme_level_label( $level ) ); ?></span>
		<?php endif; ?>
	</a>
	<div class="course-body">
		<h3><a href="<?php echo esc_url( get_permalink( $course_id ) ); ?>"><?php echo esc_html( get_the_title( $course_id ) ); ?></a></h3>
		<?php
		$excerpt = get_the_excerpt( $course_id );
		if ( $excerpt ) {
			echo '<p class="course-excerpt">' . esc_html( wp_trim_words( $excerpt, 18 ) ) . '</p>';
		}
		svtheme_stars( $course_id );
		?>
		<div class="course-meta">
			<?php if ( $lessons > 0 ) : ?>
				<span><?php svtheme_icon( 'play' ); ?><?php echo esc_html( sprintf( _n( '%s lesson', '%s lessons', $lessons, 'skillzversity-theme' ), number_format_i18n( $lessons ) ) ); ?></span>
			<?php endif; ?>
			<?php if ( $duration ) : ?>
				<span><?php svtheme_icon( 'clock' ); ?><?php echo esc_html( $duration ); ?></span>
			<?php endif; ?>
			<?php if ( $level ) : ?>
				<span><?php svtheme_icon( 'chart' ); ?><?php echo esc_html( svtheme_level_label( $level ) ); ?></span>
			<?php endif; ?>
		</div>
		<div class="course-foot">
			<?php if ( ! class_exists( 'SV_Settings' ) || SV_Settings::bool( 'show_instructor_info', true ) ) : ?>
			<span class="course-instructor">
				<?php echo get_avatar( $author_id, 34, '', '', array( 'loading' => 'lazy' ) ); ?>
				<?php echo esc_html( $author ); ?>
			</span>
			<?php endif; ?>
			<span class="course-price<?php echo $price['free'] ? ' free' : ''; ?>">
				<?php if ( $price['regular'] ) : ?><span class="was"><?php echo wp_kses_post( $price['regular'] ); ?></span><?php endif; ?>
				<?php echo wp_kses_post( $price['html'] ); ?>
			</span>
		</div>
	</div>
</article>
	<?php
}

/** Simple breadcrumb trail. */
function svtheme_breadcrumb() {
	echo '<nav class="breadcrumb" aria-label="' . esc_attr__( 'Breadcrumb', 'skillzversity-theme' ) . '">';
	echo '<a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Home', 'skillzversity-theme' ) . '</a>';
	if ( is_singular( 'sv_course' ) ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<a href="' . esc_url( get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' ) ) . '">' . esc_html__( 'Courses', 'skillzversity-theme' ) . '</a>';
		$terms = get_the_terms( get_the_ID(), 'sv_course_category' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			echo '<span class="sep" aria-hidden="true">/</span>';
			echo '<a href="' . esc_url( get_term_link( $terms[0] ) ) . '">' . esc_html( $terms[0]->name ) . '</a>';
		}
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<span aria-current="page">' . esc_html( get_the_title() ) . '</span>';
	} elseif ( is_tax( 'sv_course_category' ) ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<a href="' . esc_url( get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' ) ) . '">' . esc_html__( 'Courses', 'skillzversity-theme' ) . '</a>';
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<span aria-current="page">' . esc_html( single_term_title( '', false ) ) . '</span>';
	} elseif ( is_singular( 'post' ) ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<a href="' . esc_url( home_url( '/articles/' ) ) . '">' . esc_html__( 'Articles', 'skillzversity-theme' ) . '</a>';
		$primary_cat = function_exists( 'svtheme_primary_article_category' ) ? svtheme_primary_article_category( get_the_ID() ) : null;
		if ( $primary_cat ) {
			echo '<span class="sep" aria-hidden="true">/</span>';
			echo '<a href="' . esc_url( get_category_link( $primary_cat ) ) . '">' . esc_html( $primary_cat->name ) . '</a>';
		}
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<span aria-current="page">' . esc_html( get_the_title() ) . '</span>';
	} elseif ( is_home() && ! is_front_page() ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<span aria-current="page">' . esc_html__( 'Articles', 'skillzversity-theme' ) . '</span>';
	} elseif ( is_category() ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<a href="' . esc_url( home_url( '/articles/' ) ) . '">' . esc_html__( 'Articles', 'skillzversity-theme' ) . '</a>';
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<span aria-current="page">' . esc_html( single_cat_title( '', false ) ) . '</span>';
	} elseif ( is_page() || is_single() ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		echo '<span aria-current="page">' . esc_html( get_the_title() ) . '</span>';
	} elseif ( is_archive() ) {
		echo '<span class="sep" aria-hidden="true">/</span>';
		$archive_title = is_post_type_archive( 'sv_course' )
			? post_type_archive_title( '', false )
			: wp_strip_all_tags( get_the_archive_title() );
		echo '<span aria-current="page">' . esc_html( $archive_title ) . '</span>';
	}
	echo '</nav>';
}

/** Marketplace stats with honest fallbacks (never fabricates big numbers). */
function svtheme_stats() {
	$courses = 0;
	$counts  = wp_count_posts( 'sv_course' );
	if ( $counts && isset( $counts->publish ) ) {
		$courses = (int) $counts->publish;
	}
	$users    = count_users();
	$students = isset( $users['total_users'] ) ? (int) $users['total_users'] : 0;

	$instructors = 0;
	if ( isset( $users['avail_roles']['instructor'] ) ) {
		$instructors = (int) $users['avail_roles']['instructor'];
	}
	if ( 0 === $instructors && $courses > 0 ) {
		global $wpdb;
		$instructors = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT post_author) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
				'sv_course'
			)
		);
	}

	$lessons = 0;
	if ( $courses > 0 ) {
		$ids = get_posts(
			array(
				'post_type'      => 'sv_course',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			$lessons += svtheme_lesson_count( $id );
		}
	}

	return array(
		'courses'     => $courses,
		'students'    => $students,
		'instructors' => $instructors,
		'lessons'     => $lessons,
	);
}

/** Newsletter form handler: delegates to SV Newsletter when active (double opt-in). */
function svtheme_newsletter_handler() {
	if ( ! isset( $_POST['sv_newsletter_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_newsletter_nonce'] ) ), 'sv_newsletter' ) ) {
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
	$email = isset( $_POST['sv_newsletter_email'] ) ? sanitize_email( wp_unslash( $_POST['sv_newsletter_email'] ) ) : '';
	$name  = isset( $_POST['sv_newsletter_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_newsletter_name'] ) ) : '';
	$ok    = is_email( $email );
	if ( $ok && class_exists( '\\Skillzversity\\Newsletter\\Plugin' ) ) {
		\Skillzversity\Newsletter\Plugin::subscribe( $email, $name, 'footer' );
	}
	$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
	$back = add_query_arg( 'sv_subscribed', $ok ? '1' : '0', $back );
	wp_safe_redirect( $back );
	exit;
}
add_action( 'admin_post_nopriv_sv_newsletter', 'svtheme_newsletter_handler' );
add_action( 'admin_post_sv_newsletter', 'svtheme_newsletter_handler' );

/** Course archive: show more per page for a marketplace feel. */
function svtheme_archive_per_page( $query ) {
	if ( ! is_admin() && $query->is_main_query() && ( $query->is_post_type_archive( 'sv_course' ) || $query->is_tax( 'sv_course_category' ) ) ) {
		$per_page = class_exists( 'SV_Settings' ) ? (int) SV_Settings::get( 'courses_per_page', 12 ) : 12;
		$query->set( 'posts_per_page', max( 1, $per_page ) );
	}
}
add_action( 'pre_get_posts', 'svtheme_archive_per_page' );

/** Excerpt length tuned for cards. */
function svtheme_excerpt_length() {
	return 22;
}
add_filter( 'excerpt_length', 'svtheme_excerpt_length' );

/* ============================================================
   Branded login experience (login / register / lost password)
   Keeps the sv-guard hidden login slug and native flows intact.
   ============================================================ */

/** The theme's templates render LMS shortcodes; say so when the LMS is off. */
function svtheme_lms_dependency_notice() {
	if ( class_exists( 'SV_LMS' ) || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>' . esc_html__( 'The Skillzversity theme pairs with the Skillzversity LMS plugin (dashboard, registration and learning-player templates render its shortcodes). Activate Skillzversity LMS for the full learning experience.', 'skillzversity-theme' ) . '</p></div>';
}
add_action( 'admin_notices', 'svtheme_lms_dependency_notice' );

/** Enqueue the branded login stylesheet. */
function svtheme_login_assets() {
	$uri = get_template_directory_uri();
	$ver = file_exists( get_template_directory() . '/assets/css/login.css' ) ? (string) filemtime( get_template_directory() . '/assets/css/login.css' ) : '1.0.0';
	wp_enqueue_style( 'svtheme-login', $uri . '/assets/css/login.css', array(), $ver );
}
add_action( 'login_enqueue_scripts', 'svtheme_login_assets' );

/** Logo links home; title is the site name. */
add_filter( 'login_headerurl', static function () {
	return home_url( '/' );
} );
add_filter( 'login_headertext', static function () {
	return get_bloginfo( 'name' );
} );

/** Brand panel rendered before the form (split layout). */
function svtheme_login_brand_panel() {
	$courses  = post_type_exists( 'sv_course' ) ? (int) ( wp_count_posts( 'sv_course' )->publish ?? 0 ) : 0;
	$learners = (int) count_users()['total_users'];
	?>
	<aside class="sv-login-brand" aria-label="<?php esc_attr_e( 'About Skillzversity', 'skillzversity-theme' ); ?>">
		<a class="brand-lockup" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home">
			<?php svtheme_lockup( 'dark' ); ?>
		</a>
		<div>
			<h2><?php esc_html_e( 'Put AI to work.', 'skillzversity-theme' ); ?> <span class="grad"><?php esc_html_e( 'Build the career you want.', 'skillzversity-theme' ); ?></span></h2>
			<p class="lede"><?php esc_html_e( 'Real instructors show you how to combine AI tools with data skills to automate busywork, analyse faster, and get real work done.', 'skillzversity-theme' ); ?></p>
			<ul class="sv-login-feats">
				<?php
				$feats = array(
					__( 'AI help between lessons, answering in seconds', 'skillzversity-theme' ),
					__( 'Adaptive quizzes with instant feedback', 'skillzversity-theme' ),
					__( 'Verifiable certificates that prove your skills', 'skillzversity-theme' ),
					__( 'Lifetime access with free updates', 'skillzversity-theme' ),
				);
				foreach ( $feats as $feat ) :
					?>
					<li><span class="tick"><svg viewBox="0 0 24 24" fill="none" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg></span><span><?php echo esc_html( $feat ); ?></span></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<div class="sv-login-stats">
			<div><b><?php echo esc_html( number_format_i18n( max( $learners, 1 ) ) ); ?>+</b><span><?php esc_html_e( 'Learners', 'skillzversity-theme' ); ?></span></div>
			<div><b><?php echo esc_html( number_format_i18n( max( $courses, 1 ) ) ); ?>+</b><span><?php esc_html_e( 'Courses', 'skillzversity-theme' ); ?></span></div>
			<div><b>100%</b><span><?php esc_html_e( 'Project-based', 'skillzversity-theme' ); ?></span></div>
		</div>
	</aside>
	<?php
}
add_action( 'login_header', 'svtheme_login_brand_panel' );

/** Contextual heading above each auth form. */
function svtheme_login_heading( $message ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only action routing.
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';
	$map = array(
		'login'        => array( __( 'Welcome back', 'skillzversity-theme' ), __( 'Log in to continue your learning journey.', 'skillzversity-theme' ) ),
		'register'     => array( __( 'Create your free account', 'skillzversity-theme' ), __( 'Join Skillzversity and start learning in minutes.', 'skillzversity-theme' ) ),
		'lostpassword' => array( __( 'Reset your password', 'skillzversity-theme' ), __( 'Enter your email and we will send you a reset link.', 'skillzversity-theme' ) ),
		'rp'           => array( __( 'Choose a new password', 'skillzversity-theme' ), __( 'Pick something strong that you will remember.', 'skillzversity-theme' ) ),
		'resetpass'    => array( __( 'Choose a new password', 'skillzversity-theme' ), __( 'Pick something strong that you will remember.', 'skillzversity-theme' ) ),
	);
	$entry = $map[ $action ] ?? $map['login'];
	$head  = '<div class="sv-login-head"><p class="eyebrow">' . esc_html__( 'Skillzversity', 'skillzversity-theme' ) . '</p><h2>' . esc_html( $entry[0] ) . '</h2><p>' . esc_html( $entry[1] ) . '</p>';
	if ( 'login' === $action && get_option( 'users_can_register' ) ) {
		$head .= '<p class="sv-login-create">' . esc_html__( 'New to Skillzversity?', 'skillzversity-theme' ) . ' <a href="' . esc_url( wp_registration_url() ) . '">' . esc_html__( 'Create an account', 'skillzversity-theme' ) . '</a></p>';
	}
	$head .= '</div>';
	return $head . $message;
}
add_filter( 'login_message', 'svtheme_login_heading' );

/** Small print under the auth card. */
function svtheme_login_footer_note() {
	?>
	<p class="sv-login-foot">
		<?php esc_html_e( 'Secure sign-in · Your data stays yours', 'skillzversity-theme' ); ?><br>
		<a href="<?php echo esc_url( home_url( '/courses/' ) ); ?>"><?php esc_html_e( 'Browse courses', 'skillzversity-theme' ); ?></a>
		· <a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Skillzversity home', 'skillzversity-theme' ); ?></a>
	</p>
	<?php
}
add_action( 'login_footer', 'svtheme_login_footer_note' );

/* ---------------------------------------------------------------
 * Articles section (2026-12-15)
 * ------------------------------------------------------------- */
/** Curated article categories, in display order. */
function svtheme_article_category_slugs() {
	return array( 'career-guides', 'data-analytics', 'ai-productivity', 'company-news' );
}

/** Curated article category terms that exist. */
function svtheme_article_categories() {
	$terms = array();
	foreach ( svtheme_article_category_slugs() as $slug ) {
		$term = get_category_by_slug( $slug );
		if ( $term ) {
			$terms[] = $term;
		}
	}
	return $terms;
}

/** Primary article category for breadcrumbs / related guides. */
function svtheme_primary_article_category( $post_id ) {
	$cats = get_the_category( $post_id );
	if ( ! $cats ) {
		return null;
	}
	$priority = array( 'ai-productivity', 'career-guides', 'data-analytics', 'company-news' );
	foreach ( $priority as $slug ) {
		foreach ( $cats as $cat ) {
			if ( $slug === $cat->slug ) {
				return $cat;
			}
		}
	}
	return $cats[0];
}

/** Read time in minutes (200 wpm, minimum 1). */
function svtheme_read_time( $post_id = null ) {
	$post_id = $post_id ? (int) $post_id : (int) get_the_ID();
	$content = (string) get_post_field( 'post_content', $post_id );
	$words   = str_word_count( wp_strip_all_tags( strip_shortcodes( $content ) ) );
	return max( 1, (int) ceil( $words / 200 ) );
}

/** The five featured career guides, in editorial order. */
function svtheme_featured_article_slugs() {
	return array(
		'how-to-become-a-data-analyst-in-2026',
		'excel-vs-power-bi-vs-sql-what-should-a-beginner-learn-first',
		'how-to-build-a-data-analyst-portfolio-with-excel-and-power-bi-projects',
		'power-bi-for-beginners-dashboards-dax-and-career-projects-explained',
		'ai-skills-for-data-analysts-practical-workflows-employers-actually-want',
	);
}

function svtheme_featured_article_ids() {
	$ids = array();
	foreach ( svtheme_featured_article_slugs() as $slug ) {
		$post = get_page_by_path( $slug, OBJECT, 'post' );
		if ( $post && 'publish' === $post->post_status && ! get_post_meta( $post->ID, '_sv_seo_noindex', true ) ) {
			$ids[] = (int) $post->ID;
		}
	}
	return $ids;
}

/** Count indexable (non-noindex) posts in a category. */
function svtheme_article_category_count( $term_id ) {
	$query = new WP_Query(
		array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => 1,
			'fields'              => 'ids',
			'cat'                 => (int) $term_id,
			'ignore_sticky_posts' => true,
			'meta_query'          => array(
				'relation' => 'OR',
				array( 'key' => '_sv_seo_noindex', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_sv_seo_noindex', 'value' => '1', 'compare' => '!=' ),
			),
		)
	);
	return (int) $query->found_posts;
}

/** Articles hub / category archives: hide noindex demo posts; hub excludes featured duplicates. */
function svtheme_articles_query( $query ) {
	if ( is_admin() || ! $query->is_main_query() ) {
		return;
	}
	if ( $query->is_home() && ! $query->is_front_page() ) {
		$query->set( 'posts_per_page', 9 );
		$query->set( 'post__not_in', svtheme_featured_article_ids() );
		$query->set(
			'meta_query',
			array(
				'relation' => 'OR',
				array( 'key' => '_sv_seo_noindex', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_sv_seo_noindex', 'value' => '1', 'compare' => '!=' ),
			)
		);
	}
	if ( $query->is_category() ) {
		$query->set( 'posts_per_page', 9 );
		$query->set(
			'meta_query',
			array(
				'relation' => 'OR',
				array( 'key' => '_sv_seo_noindex', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_sv_seo_noindex', 'value' => '1', 'compare' => '!=' ),
			)
		);
	}
}
add_action( 'pre_get_posts', 'svtheme_articles_query' );

/** Legacy / non-curated category archives fold into the Articles hub. */
function svtheme_articles_category_redirect() {
	if ( is_category() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term && ! in_array( $term->slug, svtheme_article_category_slugs(), true ) ) {
			wp_safe_redirect( home_url( '/articles/' ), 301 );
			exit;
		}
	}
}
add_action( 'template_redirect', 'svtheme_articles_category_redirect', 5 );

/** Mark Articles as current across the whole articles section. */
function svtheme_articles_menu_classes( $classes, $item ) {
	$url = isset( $item->url ) ? (string) $item->url : '';
	if ( false !== strpos( $url, '/articles/' ) && ( is_home() || is_singular( 'post' ) || is_category() ) ) {
		$classes[] = 'current-menu-item';
		$classes[] = 'current-menu-ancestor';
	}
	return $classes;
}
add_filter( 'nav_menu_css_class', 'svtheme_articles_menu_classes', 10, 2 );

function svtheme_articles_menu_attrs( $atts, $item ) {
	$url = isset( $item->url ) ? (string) $item->url : '';
	if ( false !== strpos( $url, '/articles/' ) && ( is_singular( 'post' ) || is_category() ) ) {
		$atts['aria-current'] = 'page';
	}
	return $atts;
}
add_filter( 'nav_menu_link_attributes', 'svtheme_articles_menu_attrs', 10, 2 );



/* ---------------------------------------------------------------
 * Header cart icon: live count badge (WooCommerce fragments)
 * ------------------------------------------------------------- */
/** Cart item count badge HTML (also refreshed by AJAX fragments). */
function svtheme_cart_count_badge() {
	$count = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_contents_count() : 0;
	$class = $count > 0 ? 'sv-cart-count' : 'sv-cart-count is-empty';
	return '<span class="' . esc_attr( $class ) . '" aria-hidden="true">' . esc_html( number_format_i18n( $count ) ) . '</span>';
}

/** Keep the header cart badge in sync after AJAX add-to-cart. */
function svtheme_cart_fragments( $fragments ) {
	$fragments['span.sv-cart-count'] = svtheme_cart_count_badge();
	return $fragments;
}
add_filter( 'woocommerce_add_to_cart_fragments', 'svtheme_cart_fragments' );

/** Pulse the cart icon briefly when an item is added via AJAX. */
function svtheme_cart_bump_script() {
	if ( ! function_exists( 'WC' ) ) {
		return;
	}
	?>
	<script>
	(function () {
		function bump() {
			document.querySelectorAll('.sv-cart-link').forEach(function (el) {
				el.classList.remove('is-bumping');
				void el.offsetWidth;
				el.classList.add('is-bumping');
				setTimeout(function () { el.classList.remove('is-bumping'); }, 650);
			});
		}
		function refreshBadge() {
			fetch('/?wc-ajax=get_refreshed_fragments', { method: 'POST', credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (data) {
					if (data && data.fragments && data.fragments['span.sv-cart-count']) {
						document.querySelectorAll('span.sv-cart-count').forEach(function (el) {
							var tmp = document.createElement('div');
							tmp.innerHTML = data.fragments['span.sv-cart-count'];
							el.replaceWith(tmp.firstChild);
						});
					}
				})
				.catch(function () {});
		}
		if (window.jQuery) {
			window.jQuery(document.body).on('added_to_cart', bump);
			window.jQuery(document.body).on('added_to_cart removed_from_cart updated_cart_totals updated_wc_div', refreshBadge);
		}
	})();
	</script>
	<?php
}
add_action( 'wp_footer', 'svtheme_cart_bump_script', 20 );

/* sv_marketplace_rename: Shop section presented as Marketplace (2026-12-17) */
add_filter('woocommerce_page_title', function ($title) {
    return is_shop() ? 'Marketplace' : $title;
});
add_filter('woocommerce_get_breadcrumb', function ($crumbs) {
    foreach ($crumbs as $i => $c) {
        if (isset($c[0]) && $c[0] === 'Shop') {
            $crumbs[$i][0] = 'Marketplace';
        }
    }
    return $crumbs;
});
add_filter('gettext', function ($translated, $text, $domain) {
    if ($domain === 'woocommerce' && $text === 'Return to shop') {
        return 'Return to marketplace';
    }
    return $translated;
}, 10, 3);
add_action('template_redirect', function () {
    $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if ($path === 'marketplace') {
        wp_redirect(wc_get_page_permalink('shop'), 301);
        exit;
    }
});

/* ---------------------------------------------------------------
 * Career Tools hub QA fixes (2026-12-24)
 * ------------------------------------------------------------- */
/** Login page title without WordPress branding (HUB-14). */
add_filter( 'login_title', static function ( $title ) {
	return str_replace( array( ' — WordPress', ' &#8212; WordPress', ' &mdash; WordPress' ), '', (string) $title );
} );

/**
 * Canonical URL hygiene (HUB-4, HUB-12, HUB-13):
 * - http requests redirect to https (Cloudflare-aware).
 * - Uppercase paths redirect to the lowercase canonical.
 * - /tools/ is the parent slug for the tool pages; the hub itself
 *   lives at /career-tools/, so the bare /tools/ redirects there.
 * - The old /privacy-policy-2/ redirects to /privacy-policy/.
 */
add_action( 'template_redirect', static function () {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
		return;
	}
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- path only, sanitised below.
	$path = (string) parse_url( $uri, PHP_URL_PATH );
	$query = (string) parse_url( $uri, PHP_URL_QUERY );
	$suffix = '' !== $query ? '?' . $query : '';

	$proto = '';
	if ( ! empty( $_SERVER['HTTP_CF_VISITOR'] ) ) {
		$cf = json_decode( (string) wp_unslash( $_SERVER['HTTP_CF_VISITOR'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$proto = isset( $cf['scheme'] ) ? (string) $cf['scheme'] : '';
	}
	if ( '' === $proto && ! empty( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
		$proto = strtolower( trim( explode( ',', (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) )[0] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
	$is_https = is_ssl() || 'https' === $proto;
	$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : 'skillzversity.com';

	$target_path = $path;
	if ( '/tools/' === $path || '/tools' === $path ) {
		$target_path = '/career-tools/';
	} elseif ( '/privacy-policy-2/' === $path || '/privacy-policy-2' === $path ) {
		$target_path = '/privacy-policy/';
	} elseif ( preg_match( '/[A-Z]/', $path )
		&& ! preg_match( '#^/(wp-admin|wp-content|wp-includes|wp-json)/#', $path )
		&& ! preg_match( '/\.[a-zA-Z0-9]{2,5}$/', $path ) ) {
		$target_path = strtolower( $path );
	}

	if ( ! $is_https || $target_path !== $path ) {
		wp_redirect( 'https://' . $host . $target_path . $suffix, 301 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- same-host canonical redirect.
		exit;
	}
}, 1 );

/**
 * Hub and privacy pages carry no cart interaction: drop WooCommerce
 * storefront assets there (HUB-16). Shop, cart, checkout, course and
 * tool pages keep everything.
 */
add_action( 'wp_print_footer_scripts', static function () {
	if ( is_page( array( 'career-tools', 'privacy-policy', 'privacy-policy-2' ) ) ) {
		wp_dequeue_script( 'sourcebuster' );
		wp_dequeue_script( 'wc-order-attribution' );
	}
}, 1 );
add_action( 'wp_enqueue_scripts', static function () {
	if ( ! is_page( array( 'career-tools', 'privacy-policy', 'privacy-policy-2' ) ) ) {
		return;
	}
	foreach ( array( 'woocommerce-layout', 'woocommerce-smallscreen', 'woocommerce-general', 'wc-blocks-style' ) as $handle ) {
		wp_dequeue_style( $handle );
	}
	foreach ( array( 'wc-add-to-cart', 'woocommerce', 'jquery-blockui', 'js-cookie', 'sourcebuster', 'wc-sourcebuster', 'wc-order-attribution' ) as $handle ) {
		wp_dequeue_script( $handle );
	}
}, 999 );

/** Hub cards use real headings inside links; wpautop would split them (HUB-11). */
add_filter( 'the_content', static function ( $content ) {
	if ( is_page( array( 'career-tools', 'tools' ) ) ) {
		remove_filter( 'the_content', 'wpautop' );
	}
	return $content;
}, 9 );
