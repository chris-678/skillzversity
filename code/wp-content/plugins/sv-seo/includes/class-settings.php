<?php
/** Settings screen (Settings > Skillzversity SEO) via the Settings API. @package Skillzversity\Seo */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

final class Settings {
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'register' ) );
	}

	public static function menu(): void {
		add_options_page( __( 'Skillzversity SEO', 'sv-seo' ), __( 'Skillzversity SEO', 'sv-seo' ), 'manage_options', 'sv-seo', array( self::class, 'render_page' ) );
	}

	public static function register(): void {
		register_setting( 'sv_seo', OPTION_KEY, array( 'type' => 'array', 'sanitize_callback' => array( self::class, 'sanitize' ), 'default' => defaults() ) );
		add_settings_section( 'sv_seo_titles', __( 'Titles & descriptions', 'sv-seo' ), '__return_false', 'sv-seo' );
		add_settings_section( 'sv_seo_social', __( 'Social & organization', 'sv-seo' ), '__return_false', 'sv-seo' );
		add_settings_section( 'sv_seo_features', __( 'Features', 'sv-seo' ), '__return_false', 'sv-seo' );

		// key => [section, label, type, help]
		$fields = array(
			'title_template' => array( 'sv_seo_titles', __( 'Title template', 'sv-seo' ), 'text', __( 'Tokens: %title% %sitename% %sep%', 'sv-seo' ) ),
			'title_separator' => array( 'sv_seo_titles', __( 'Title separator', 'sv-seo' ), 'text', '' ),
			'home_title' => array( 'sv_seo_titles', __( 'Home title override', 'sv-seo' ), 'text', __( 'Optional full home title. Leave empty for "Site | Tagline".', 'sv-seo' ) ),
			'home_description' => array( 'sv_seo_titles', __( 'Home meta description', 'sv-seo' ), 'textarea', __( 'Aim for 150-160 characters.', 'sv-seo' ) ),
			'default_og_image' => array( 'sv_seo_social', __( 'Default Open Graph image URL', 'sv-seo' ), 'url', __( '1200x630 recommended. Used when a post has no featured image.', 'sv-seo' ) ),
			'twitter_site' => array( 'sv_seo_social', __( 'X / Twitter handle', 'sv-seo' ), 'text', __( 'e.g. @Skillzversity', 'sv-seo' ) ),
			'org_name' => array( 'sv_seo_social', __( 'Organization name', 'sv-seo' ), 'text', __( 'Defaults to the site name.', 'sv-seo' ) ),
			'org_logo' => array( 'sv_seo_social', __( 'Organization logo URL', 'sv-seo' ), 'url', '' ),
			'social_facebook' => array( 'sv_seo_social', __( 'Facebook URL', 'sv-seo' ), 'url', '' ),
			'social_twitter' => array( 'sv_seo_social', __( 'X / Twitter URL', 'sv-seo' ), 'url', '' ),
			'social_linkedin' => array( 'sv_seo_social', __( 'LinkedIn URL', 'sv-seo' ), 'url', '' ),
			'social_youtube' => array( 'sv_seo_social', __( 'YouTube URL', 'sv-seo' ), 'url', '' ),
			'social_instagram' => array( 'sv_seo_social', __( 'Instagram URL', 'sv-seo' ), 'url', '' ),
				'social_telegram' => array( 'sv_seo_social', __( 'Telegram URL', 'sv-seo' ), 'url', '' ),
				'social_discord' => array( 'sv_seo_social', __( 'Discord URL', 'sv-seo' ), 'url', '' ),
				'org_email' => array( 'sv_seo_social', __( 'Organization email', 'sv-seo' ), 'text', '' ),
				'courses_title' => array( 'sv_seo_titles', __( 'Courses archive title', 'sv-seo' ), 'text', __( 'Raw title before the template adds the site name.', 'sv-seo' ) ),
				'courses_description' => array( 'sv_seo_titles', __( 'Courses archive description', 'sv-seo' ), 'textarea', __( 'Aim for 150-160 characters.', 'sv-seo' ) ),
			'enable_sitemap' => array( 'sv_seo_features', __( 'Enable XML sitemap (/sitemap.xml)', 'sv-seo' ), 'checkbox', '' ),
			'enable_schema' => array( 'sv_seo_features', __( 'Enable schema (JSON-LD)', 'sv-seo' ), 'checkbox', '' ),
			'enable_breadcrumbs' => array( 'sv_seo_features', __( 'Enable breadcrumbs ([sv_breadcrumbs])', 'sv-seo' ), 'checkbox', '' ),
			'noindex_archives' => array( 'sv_seo_features', __( 'Noindex archives (categories, tags, dates, authors)', 'sv-seo' ), 'checkbox', '' ),
			'noindex_search' => array( 'sv_seo_features', __( 'Noindex search results', 'sv-seo' ), 'checkbox', '' ),
		);
		foreach ( $fields as $key => $f ) {
			add_settings_field( $key, $f[1], array( self::class, 'render_field' ), 'sv-seo', $f[0], array( 'key' => $key, 'type' => $f[2], 'help' => $f[3], 'label_for' => 'sv_seo_' . $key ) );
		}
	}

	/** Sanitize the whole settings array; unknown keys are dropped. @param mixed $input @return array<string,mixed> */
	public static function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = defaults();
		foreach ( array( 'title_template', 'title_separator', 'home_title', 'twitter_site', 'org_name', 'courses_title' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? sanitize_text_field( wp_unslash( $input[ $k ] ) ) : $out[ $k ];
		}
		$out['home_description'] = isset( $input['home_description'] ) ? sanitize_textarea_field( wp_unslash( $input['home_description'] ) ) : $out['home_description'];
			$out['courses_description'] = isset( $input['courses_description'] ) ? sanitize_textarea_field( wp_unslash( $input['courses_description'] ) ) : $out['courses_description'];
			$out['org_email'] = isset( $input['org_email'] ) ? sanitize_email( wp_unslash( $input['org_email'] ) ) : $out['org_email'];
		foreach ( array( 'default_og_image', 'org_logo', 'social_facebook', 'social_twitter', 'social_linkedin', 'social_youtube', 'social_instagram', 'social_telegram', 'social_discord' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? esc_url_raw( wp_unslash( $input[ $k ] ) ) : $out[ $k ];
		}
		foreach ( array( 'enable_sitemap', 'enable_schema', 'enable_breadcrumbs', 'noindex_archives', 'noindex_search' ) as $k ) {
			$out[ $k ] = empty( $input[ $k ] ) ? 0 : 1;
		}
		if ( '' === trim( (string) $out['title_template'] ) ) {
			$out['title_template'] = '%title% %sep% %sitename%';
		}
		if ( '' === trim( (string) $out['title_separator'] ) ) {
			$out['title_separator'] = '|';
		}
		return $out;
	}

	/** @param array{key:string,type:string,help:string} $args */
	public static function render_field( array $args ): void {
		$value = settings( $args['key'] );
		$id    = 'sv_seo_' . $args['key'];
		$name  = OPTION_KEY . '[' . $args['key'] . ']';
		if ( 'checkbox' === $args['type'] ) {
			printf( '<input type="checkbox" id="%s" name="%s" value="1" %s />', esc_attr( $id ), esc_attr( $name ), checked( 1, (int) $value, false ) );
		} elseif ( 'textarea' === $args['type'] ) {
			printf( '<textarea id="%s" name="%s" rows="3" class="large-text">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( (string) $value ) );
		} else {
			printf( '<input type="%s" id="%s" name="%s" value="%s" class="%s" />', 'url' === $args['type'] ? 'url' : 'text', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ), 'url' === $args['type'] ? 'regular-text code' : 'regular-text' );
		}
		if ( '' !== $args['help'] ) {
			printf( '<p class="description">%s</p>', esc_html( $args['help'] ) );
		}
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'sv-seo' ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Skillzversity SEO', 'sv-seo' ); ?></h1>
			<p><?php /* translators: %s: sitemap URL */ printf( esc_html__( 'Sitemap: %s', 'sv-seo' ), '<a href="' . esc_url( home_url( '/sitemap.xml' ) ) . '" target="_blank" rel="noopener">' . esc_html( home_url( '/sitemap.xml' ) ) . '</a>' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'sv_seo' ); do_settings_sections( 'sv-seo' ); submit_button(); // settings_fields() adds the nonce; core checks capabilities. ?>
			</form>
		</div>
		<?php
	}
}
