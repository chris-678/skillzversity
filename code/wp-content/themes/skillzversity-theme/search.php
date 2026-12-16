<?php
/**
 * Search results.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="page-hero">
	<div class="wrap">
		<span class="eyebrow"><?php esc_html_e( 'Search', 'skillzversity-theme' ); ?></span>
		<h1>
			<?php
			printf(
				/* translators: %s: search query. */
				esc_html__( 'Results for “%s”', 'skillzversity-theme' ),
				esc_html( get_search_query() )
			);
			?>
		</h1>
		<form role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" style="max-width:32rem;margin-top:var(--s-3)">
			<div class="search-field-wrap">
				<?php svtheme_icon( 'search' ); ?>
				<label class="screen-reader-text" for="sv-search-field"><?php esc_html_e( 'Search', 'skillzversity-theme' ); ?></label>
				<input type="search" id="sv-search-field" name="s" value="<?php echo esc_attr( get_search_query() ); ?>" placeholder="<?php esc_attr_e( 'Search courses and articles…', 'skillzversity-theme' ); ?>">
			</div>
		</form>
	</div>
</section>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<?php if ( have_posts() ) : ?>
			<div class="grid grid-3">
				<?php
				while ( have_posts() ) :
					the_post();
					if ( 'sv_course' === get_post_type() ) {
						svtheme_course_card( get_the_ID() );
					} else {
						get_template_part( 'template-parts/post-card' );
					}
				endwhile;
				?>
			</div>
			<nav class="pagination" aria-label="<?php esc_attr_e( 'Search result pages', 'skillzversity-theme' ); ?>">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'prev_text' => __( '← Prev', 'skillzversity-theme' ),
							'next_text' => __( 'Next →', 'skillzversity-theme' ),
						)
					)
				);
				?>
			</nav>
		<?php else : ?>
			<div class="empty-state">
				<div class="empty-ic"><?php svtheme_icon( 'search' ); ?></div>
				<h3><?php esc_html_e( 'No matches found', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Try different keywords — or browse the catalogue by category.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-primary" href="<?php echo esc_url( get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' ) ); ?>"><?php esc_html_e( 'Browse courses', 'skillzversity-theme' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
</section>

<?php
get_footer();
