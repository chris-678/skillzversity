<?php
/**
 * Plugin Name:       Skillzversity SEO
 * Description:       Lean SEO for Skillzversity: titles, meta descriptions, canonical/robots, Open Graph, XML sitemap, schema and breadcrumbs. Replaces All in One SEO + Site Kit SEO.
 * Version:           1.0.0
 * Author:            Skillzversity
 * Text Domain:       sv-seo
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Filters: sv_seo_title, sv_seo_description, sv_seo_canonical, sv_seo_og_image, sv_seo_schema, sv_seo_sitemap_post_types, sv_seo_breadcrumbs_trail, sv_seo_settings_defaults, sv_seo_robots (documented at call sites).
 * @package Skillzversity\Seo
 */
namespace Skillzversity\Seo;
defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.0';
const OPTION_KEY = 'sv_seo_settings';
const META_TITLE = '_sv_seo_title';
const META_DESC = '_sv_seo_description';
const META_KEY = '_sv_seo_keyphrase';
const META_NOINDEX = '_sv_seo_noindex';
const META_OG = '_sv_seo_og_image';

/** @return array<string,mixed> Default settings, merged with the stored option on every read. Filter: sv_seo_settings_defaults. */
function defaults(): array {
	return (array) apply_filters( 'sv_seo_settings_defaults', array(
		'title_template' => '%title% %sep% %sitename%', 'title_separator' => '|', 'home_title' => '', 'home_description' => '',
		'default_og_image' => '', 'twitter_site' => '', 'org_name' => '', 'org_logo' => '',
		'social_facebook' => '', 'social_twitter' => '', 'social_linkedin' => '', 'social_youtube' => '', 'social_instagram' => '', 'social_telegram' => '', 'social_discord' => '', 'org_email' => '', 'courses_title' => '', 'courses_description' => '',
		'enable_sitemap' => 1, 'enable_schema' => 1, 'enable_breadcrumbs' => 1, 'noindex_archives' => 0, 'noindex_search' => 1,
	) );
}

/** Read one setting (or the whole merged array when $key is null). */
function settings( ?string $key = null ): mixed {
	$all = array_merge( defaults(), (array) get_option( OPTION_KEY, array() ) );
	return null === $key ? $all : ( $all[ $key ] ?? null );
}

/** Post types that get the SEO meta box. Filter: sv_seo_meta_box_post_types. @return string[] */
function meta_box_post_types(): array {
	$types = (array) apply_filters( 'sv_seo_meta_box_post_types', array( 'post', 'page', 'sv_course', 'sv_lesson', 'sv_quiz' ) );
	return array_values( array_filter( $types, 'post_type_exists' ) );
}

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-meta-box.php';
require_once __DIR__ . '/includes/class-output.php';
require_once __DIR__ . '/includes/class-schema.php';
require_once __DIR__ . '/includes/class-breadcrumbs.php';
require_once __DIR__ . '/includes/class-sitemap.php';
require_once __DIR__ . '/includes/breadcrumbs.php'; // Global sv_seo_breadcrumbs() helper + shortcode.

/** Wire all hooks. Core title-tag support is respected via document_title_parts. */
function init(): void {
	Settings::init();
	Meta_Box::init();
	Output::init();
	Schema::init();
	Sitemap::init();
	remove_action( 'wp_head', 'rel_canonical' ); // We output our own canonical; avoid duplicates.
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\init' );

function activate(): void {
	if ( false === get_option( OPTION_KEY, false ) ) {
		add_option( OPTION_KEY, defaults(), '', false ); // autoload=no: only needed when rendering.
	}
	Sitemap::add_rewrite_rule();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );

function deactivate(): void {
	flush_rewrite_rules();
	delete_transient( Sitemap::TRANSIENT );
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );
