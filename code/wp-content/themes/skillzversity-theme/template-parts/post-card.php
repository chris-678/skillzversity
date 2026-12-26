<?php
/**
 * Article card (used by Articles hub, category archives, search and related guides).
 *
 * @package Skillzversity_Theme
 */

$sv_primary_cat = svtheme_primary_article_category( get_the_ID() );
$sv_read_time   = svtheme_read_time( get_the_ID() );
?>
<article <?php post_class( 'post-card' ); ?>>
	<?php if ( has_post_thumbnail() ) : ?>
		<a class="post-thumb" href="<?php the_permalink(); ?>" aria-hidden="true" tabindex="-1">
			<?php the_post_thumbnail( 'sv-card', array( 'loading' => 'lazy', 'decoding' => 'async', 'alt' => get_the_title() ) ); ?>
		</a>
	<?php else : ?>
		<a class="post-thumb post-thumb-fallback" href="<?php the_permalink(); ?>" aria-hidden="true" tabindex="-1">
			<span><?php echo esc_html( svtheme_initials( get_the_title() ) ); ?></span>
		</a>
	<?php endif; ?>
	<div class="post-body">
		<?php if ( $sv_primary_cat ) : ?>
			<p class="post-card-cat">
				<a class="chip" href="<?php echo esc_url( get_category_link( $sv_primary_cat ) ); ?>"><?php echo esc_html( $sv_primary_cat->name ); ?></a>
			</p>
		<?php endif; ?>
		<h3><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3>
		<p class="post-excerpt"><?php echo esc_html( wp_trim_words( get_the_excerpt(), 20 ) ); ?></p>
		<p class="post-meta post-card-meta">
			<span><?php echo esc_html( get_the_date() ); ?></span>
			<span><?php echo esc_html( sprintf( __( '%s min read', 'skillzversity-theme' ), number_format_i18n( $sv_read_time ) ) ); ?></span>
		</p>
		<p style="margin-top:auto;padding-top:.6rem">
			<a href="<?php the_permalink(); ?>" style="font-weight:700;font-size:var(--step--1)"><?php esc_html_e( 'Read article', 'skillzversity-theme' ); ?> →</a>
		</p>
	</div>
</article>
