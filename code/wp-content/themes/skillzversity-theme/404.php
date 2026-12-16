<?php
/**
 * 404 — page not found.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="section" style="text-align:center;padding-block:clamp(4rem,10vw,7rem)">
	<div class="wrap-narrow">
		<p class="notfound-code" aria-hidden="true">404</p>
		<h1><?php esc_html_e( 'This lesson is missing', 'skillzversity-theme' ); ?></h1>
		<p class="lead" style="margin-inline:auto"><?php esc_html_e( 'The page you are looking for may have moved, or the link may be out of date. Let’s get you back on track.', 'skillzversity-theme' ); ?></p>
		<form role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" style="max-width:28rem;margin:var(--s-4) auto">
			<div class="search-field-wrap">
				<?php svtheme_icon( 'search' ); ?>
				<label class="screen-reader-text" for="sv-404-search"><?php esc_html_e( 'Search', 'skillzversity-theme' ); ?></label>
				<input type="search" id="sv-404-search" name="s" placeholder="<?php esc_attr_e( 'Search courses and articles…', 'skillzversity-theme' ); ?>">
			</div>
		</form>
		<p style="display:flex;gap:.8rem;justify-content:center;flex-wrap:wrap">
			<a class="btn btn-accent btn-lg" href="<?php echo esc_url( get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' ) ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
			<a class="btn btn-ghost btn-lg" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back home', 'skillzversity-theme' ); ?></a>
		</p>
	</div>
</section>

<?php
get_footer();
