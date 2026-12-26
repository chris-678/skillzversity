<?php
/**
 * Single blog post.
 *
 * @package Skillzversity_Theme
 */

get_header();
?>

<?php
while ( have_posts() ) :
	the_post();
	?>
	<article <?php post_class(); ?>>
		<section class="page-hero">
			<div class="wrap-narrow">
				<?php svtheme_breadcrumb(); ?>
				<?php
				$cats = get_the_category();
				if ( $cats ) {
					$curated = array();
					foreach ( svtheme_article_category_slugs() as $slug ) {
						foreach ( $cats as $cat ) {
							if ( $slug === $cat->slug ) {
								$curated[] = $cat;
							}
						}
					}
					$cats = $curated ? $curated : $cats;
					echo '<p class="post-cat-chips" style="margin-bottom:.8rem">';
					foreach ( $cats as $cat ) {
						echo '<a class="chip" href="' . esc_url( get_category_link( $cat ) ) . '">' . esc_html( $cat->name ) . '</a> ';
					}
					echo '</p>';
				}
				?>
				<h1><?php the_title(); ?></h1>
				<?php if ( has_excerpt() ) : ?>
					<p class="lead"><?php echo esc_html( get_the_excerpt() ); ?></p>
				<?php endif; ?>
				<p class="post-meta" style="margin-top:var(--s-3)">
					<span><?php echo esc_html( sprintf( __( 'By %s', 'skillzversity-theme' ), get_the_author() ) ); ?></span>
					<span><?php echo esc_html( get_the_date() ); ?></span>
					<span><?php echo esc_html( sprintf( __( '%s min read', 'skillzversity-theme' ), number_format_i18n( svtheme_read_time( get_the_ID() ) ) ) ); ?></span>
				</p>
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
				?>

				<?php if ( get_the_tags() ) : ?>
					<div class="tag-list">
						<?php
						foreach ( get_the_tags() as $tag ) {
							echo '<a class="chip chip-neutral" href="' . esc_url( get_tag_link( $tag ) ) . '">#' . esc_html( $tag->name ) . '</a>';
						}
						?>
					</div>
				<?php endif; ?>

				<?php
				$sv_content_text = (string) get_the_content();
				$sv_has_cta      = false !== strpos( $sv_content_text, 'Create a free account' ) || false !== strpos( $sv_content_text, 'create a free account' );
				if ( ! $sv_has_cta ) :
					$sv_courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
					?>
					<div class="article-cta">
						<h3><?php esc_html_e( 'Find your path. Build your skills.', 'skillzversity-theme' ); ?></h3>
						<p><?php esc_html_e( 'Skillzversity sells careers, not courses. Explore project-based training with real instructors and take the next step toward the role you want.', 'skillzversity-theme' ); ?></p>
						<p class="article-cta-actions">
							<a class="btn btn-primary" href="<?php echo esc_url( $sv_courses_url ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
							<?php if ( get_option( 'users_can_register' ) ) : ?>
								<a class="btn btn-ghost" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create free account', 'skillzversity-theme' ); ?></a>
							<?php endif; ?>
						</p>
					</div>
				<?php endif; ?>

				<?php
				$sv_primary_cat = svtheme_primary_article_category( get_the_ID() );
				$sv_related_args = array(
					'post_type'           => 'post',
					'post_status'         => 'publish',
					'posts_per_page'      => 3,
					'post__not_in'        => array( get_the_ID() ),
					'ignore_sticky_posts' => true,
					'orderby'             => 'date',
					'order'               => 'DESC',
					'meta_query'          => array(
						'relation' => 'OR',
						array( 'key' => '_sv_seo_noindex', 'compare' => 'NOT EXISTS' ),
						array( 'key' => '_sv_seo_noindex', 'value' => '1', 'compare' => '!=' ),
					),
				);
				if ( $sv_primary_cat ) {
					$sv_related_args['cat'] = (int) $sv_primary_cat->term_id;
				}
				$sv_related = new WP_Query( $sv_related_args );
				if ( $sv_related->post_count < 3 ) {
					$sv_fill_args = $sv_related_args;
					unset( $sv_fill_args['cat'] );
					$sv_fill_args['post__not_in'] = array_merge( array( get_the_ID() ), wp_list_pluck( $sv_related->posts, 'ID' ) );
					$sv_fill_args['posts_per_page'] = 3 - $sv_related->post_count;
					$sv_fill = new WP_Query( $sv_fill_args );
					$sv_related->posts = array_merge( $sv_related->posts, $sv_fill->posts );
					$sv_related->post_count = count( $sv_related->posts );
				}
				if ( $sv_related->have_posts() ) :
					?>
					<section class="related-guides" aria-label="<?php esc_attr_e( 'Related guides', 'skillzversity-theme' ); ?>">
						<h2><?php esc_html_e( 'Related guides', 'skillzversity-theme' ); ?></h2>
						<div class="grid grid-3">
							<?php
							while ( $sv_related->have_posts() ) :
								$sv_related->the_post();
								get_template_part( 'template-parts/post-card' );
							endwhile;
							wp_reset_postdata();
							?>
						</div>
					</section>
				<?php endif; ?>

				<div class="author-box">
					<?php echo get_avatar( get_the_author_meta( 'ID' ), 120, '', get_the_author(), array( 'loading' => 'lazy' ) ); ?>
					<div>
						<h3 style="margin-bottom:.3rem"><?php echo esc_html( get_the_author() ); ?></h3>
						<?php if ( get_the_author_meta( 'description' ) ) : ?>
							<p><?php echo esc_html( get_the_author_meta( 'description' ) ); ?></p>
						<?php else : ?>
							<p><?php esc_html_e( 'Writing for Skillzversity about AI, data and digital careers.', 'skillzversity-theme' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<nav style="display:flex;justify-content:space-between;gap:1rem;margin-top:var(--s-5);flex-wrap:wrap" aria-label="<?php esc_attr_e( 'More articles', 'skillzversity-theme' ); ?>">
					<span><?php previous_post_link( '%link', '← %title' ); ?></span>
					<span><?php next_post_link( '%link', '%title →' ); ?></span>
				</nav>

				<?php
				if ( comments_open() || get_comments_number() ) {
					comments_template();
				}
				?>
			</div>
		</section>
	</article>
	<?php
endwhile;

get_footer();
