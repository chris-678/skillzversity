<?php
/**
 * Articles hub (posts home at /articles/).
 *
 * @package Skillzversity_Theme
 */

get_header();

$sv_paged       = max( 1, (int) get_query_var( 'paged' ) );
$sv_featured_ids = svtheme_featured_article_ids();
$sv_courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
?>

<section class="page-hero articles-hero">
	<div class="wrap">
		<?php svtheme_breadcrumb(); ?>
		<span class="eyebrow"><?php esc_html_e( 'Skillzversity Articles', 'skillzversity-theme' ); ?></span>
		<h1><?php esc_html_e( 'Articles &', 'skillzversity-theme' ); ?> <span class="grad-text"><?php esc_html_e( 'Career Guides', 'skillzversity-theme' ); ?></span></h1>
		<p class="lead"><?php esc_html_e( 'Practical guides to build the skills the future pays for — data analytics, Excel, Power BI, SQL and AI workflows, written to move you from where you are to the career you want.', 'skillzversity-theme' ); ?></p>
		<div class="articles-hero-ctas">
			<a class="btn btn-primary" href="#start-here"><?php esc_html_e( 'Start with the guides', 'skillzversity-theme' ); ?></a>
			<a class="btn btn-ghost" href="<?php echo esc_url( $sv_courses_url ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
		</div>
	</div>
</section>

<?php if ( 1 === $sv_paged && $sv_featured_ids ) : ?>
<section class="section articles-featured" id="start-here" style="padding-top:var(--s-4)">
	<div class="wrap">
		<div class="section-head">
			<span class="eyebrow"><?php esc_html_e( 'Start here', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Five guides to begin your data career', 'skillzversity-theme' ); ?></h2>
			<p><?php esc_html_e( 'New to data analytics? Read these in order: pick your path, choose your first tool, build proof of work, and learn the AI workflows employers actually ask for.', 'skillzversity-theme' ); ?></p>
		</div>
		<div class="grid grid-3">
			<?php
			$sv_featured_query = new WP_Query(
				array(
					'post_type'           => 'post',
					'post_status'         => 'publish',
					'post__in'            => $sv_featured_ids,
					'orderby'             => 'post__in',
					'posts_per_page'      => count( $sv_featured_ids ),
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
				)
			);
			while ( $sv_featured_query->have_posts() ) :
				$sv_featured_query->the_post();
				get_template_part( 'template-parts/post-card' );
			endwhile;
			wp_reset_postdata();
			?>
			<article class="post-card post-card-cta">
				<div class="post-body">
					<span class="chip chip-orange"><?php esc_html_e( 'Your next step', 'skillzversity-theme' ); ?></span>
					<h3><?php esc_html_e( 'Turn a guide into a career move', 'skillzversity-theme' ); ?></h3>
					<p class="post-excerpt"><?php esc_html_e( 'Guides show you the path. Project-based courses with real instructors help you walk it — with practice, feedback and a certificate to prove your skills.', 'skillzversity-theme' ); ?></p>
					<p style="margin-top:auto;padding-top:.6rem;display:flex;gap:.6rem;flex-wrap:wrap">
						<a class="btn btn-primary btn-sm" href="<?php echo esc_url( $sv_courses_url ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
						<?php if ( get_option( 'users_can_register' ) ) : ?>
							<a class="btn btn-ghost btn-sm" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create free account', 'skillzversity-theme' ); ?></a>
						<?php endif; ?>
					</p>
				</div>
			</article>
		</div>
	</div>
</section>
<?php endif; ?>

<section class="section" style="padding-top:var(--s-4)">
	<div class="wrap">
		<div class="section-head">
			<span class="eyebrow"><?php esc_html_e( 'Browse articles', 'skillzversity-theme' ); ?></span>
			<h2><?php echo 1 === $sv_paged ? esc_html__( 'Latest articles', 'skillzversity-theme' ) : esc_html__( 'More articles', 'skillzversity-theme' ); ?></h2>
		</div>

		<?php get_template_part( 'template-parts/article-filters' ); ?>

		<?php if ( have_posts() ) : ?>
			<div class="grid grid-3">
				<?php
				while ( have_posts() ) :
					the_post();
					get_template_part( 'template-parts/post-card' );
				endwhile;
				?>
			</div>
			<nav class="pagination" aria-label="<?php esc_attr_e( 'Article pages', 'skillzversity-theme' ); ?>">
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
				<div class="empty-ic"><?php svtheme_icon( 'book' ); ?></div>
				<h3><?php esc_html_e( 'Nothing published yet', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Fresh articles are on the way. In the meantime, explore our courses.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-primary" href="<?php echo esc_url( $sv_courses_url ); ?>"><?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
</section>

<?php
get_footer();
