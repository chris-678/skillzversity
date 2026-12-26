<?php
/**
 * Standard page template.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<?php
while ( have_posts() ) :
	the_post();
	?>
	<section class="page-hero">
		<div class="wrap-narrow">
			<?php svtheme_breadcrumb(); ?>
			<h1><?php the_title(); ?></h1>
			<?php if ( has_excerpt() ) : ?>
				<p class="lead"><?php echo esc_html( get_the_excerpt() ); ?></p>
			<?php endif; ?>
		</div>
	</section>

	<section class="section" style="padding-top:var(--s-4)">
		<div class="wrap-narrow">
			<?php if ( has_post_thumbnail() ) : ?>
				<figure class="single-hero-img"><?php the_post_thumbnail( 'sv-hero', array( 'loading' => 'eager', 'alt' => get_the_title() ) ); ?></figure>
			<?php endif; ?>
			<div class="prose"><?php the_content(); ?></div>
			<?php
			wp_link_pages(
				array(
					'before' => '<nav class="pagination" aria-label="' . esc_attr__( 'Page', 'skillzversity-theme' ) . '">',
					'after'  => '</nav>',
				)
			);
			if ( comments_open() || get_comments_number() ) {
				comments_template();
			}
			?>
		</div>
	</section>
	<?php
endwhile;

get_footer();
