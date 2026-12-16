<?php
/**
 * Generic archive (categories, tags, authors, dates).
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<section class="page-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<h1><?php echo esc_html( get_the_archive_title() ); ?></h1>
		<?php if ( get_the_archive_description() ) : ?>
			<p class="lead"><?php echo wp_kses_post( get_the_archive_description() ); ?></p>
		<?php endif; ?>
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
			<nav class="pagination" aria-label="<?php esc_attr_e( 'Archive pages', 'skillzversity-theme' ); ?>">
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
				<h3><?php esc_html_e( 'Nothing here yet', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'This archive is empty for now. Try the course catalogue instead.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-primary" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back home', 'skillzversity-theme' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
</section>

<?php
get_footer();
