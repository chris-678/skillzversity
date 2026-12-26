<?php
/**
 * Shared marketplace body for the course archive and category pages.
 * Expects $args['active_term'] (slug or '') via get_template_part args.
 *
 * @package Skillzversity_Theme
 */

$active_term = isset( $args['active_term'] ) ? (string) $args['active_term'] : '';
$all_url     = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
$terms       = get_terms(
	array(
		'taxonomy'   => 'sv_course_category',
		'hide_empty' => true, // Empty categories only bury the catalogue (HUB-8/HUB-17).
		'orderby'    => 'name',
	)
);
?>
<?php
$sv_show_search = ! class_exists( 'SV_Settings' ) || SV_Settings::bool( 'enable_course_search', true );
$sv_show_filter = ! class_exists( 'SV_Settings' ) || SV_Settings::bool( 'enable_course_filter', true );
?>
<?php if ( $sv_show_search || $sv_show_filter ) : ?>
<div class="filter-bar" data-course-filter>
	<?php if ( $sv_show_search ) : ?>
	<div class="filter-row">
		<div class="search-field-wrap">
			<?php svtheme_icon( 'search' ); ?>
			<label class="screen-reader-text" for="sv-course-search"><?php esc_html_e( 'Search courses', 'skillzversity-theme' ); ?></label>
			<input type="search" id="sv-course-search" data-filter-search placeholder="<?php esc_attr_e( 'Search courses…', 'skillzversity-theme' ); ?>" autocomplete="off">
		</div>
		<span class="results-count" data-results-count aria-live="polite"></span>
	</div>
	<?php endif; ?>
	<?php if ( $sv_show_filter && $terms && ! is_wp_error( $terms ) ) : ?>
		<button class="filter-toggle" type="button" data-filter-toggle aria-expanded="false" aria-controls="sv-category-filters"><?php esc_html_e( 'Filter by category', 'skillzversity-theme' ); ?> <span aria-hidden="true">▾</span></button>
		<div class="filter-row filter-pills" id="sv-category-filters" role="group" aria-label="<?php esc_attr_e( 'Filter by category', 'skillzversity-theme' ); ?>">
			<a class="pill<?php echo '' === $active_term ? ' active' : ''; ?>" href="<?php echo esc_url( $all_url ); ?>" data-filter-pill=""><?php esc_html_e( 'All courses', 'skillzversity-theme' ); ?></a>
			<?php foreach ( $terms as $term ) : ?>
				<a class="pill<?php echo $active_term === $term->slug ? ' active' : ''; ?>" href="<?php echo esc_url( get_term_link( $term ) ); ?>" data-filter-pill="<?php echo esc_attr( $term->slug ); ?>"><?php echo esc_html( $term->name ); ?></a>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
<?php endif; ?>

<?php if ( have_posts() ) : ?>
	<h2 class="screen-reader-text"><?php esc_html_e( 'Courses', 'skillzversity-theme' ); ?></h2>
	<div class="course-grid" data-course-grid>
		<?php
		while ( have_posts() ) :
			the_post();
			svtheme_course_card( get_the_ID() );
		endwhile;
		?>
	</div>

	<div class="empty-state" data-filter-empty hidden>
		<div class="empty-ic"><?php svtheme_icon( 'search' ); ?></div>
		<h2><?php esc_html_e( 'No courses match that search', 'skillzversity-theme' ); ?></h2>
		<p><?php esc_html_e( 'Try a different keyword, or browse the full catalogue — your next skill is in here somewhere.', 'skillzversity-theme' ); ?></p>
		<button class="btn btn-primary" type="button" data-filter-reset><?php esc_html_e( 'Show all courses', 'skillzversity-theme' ); ?></button>
	</div>

	<nav class="pagination" aria-label="<?php esc_attr_e( 'Course pages', 'skillzversity-theme' ); ?>">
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
		<h2><?php esc_html_e( 'No courses here yet', 'skillzversity-theme' ); ?></h2>
		<p><?php esc_html_e( 'This shelf is being stocked. Check back soon, or explore the full catalogue in the meantime.', 'skillzversity-theme' ); ?></p>
		<a class="btn btn-primary" href="<?php echo esc_url( $all_url ); ?>"><?php esc_html_e( 'Browse all courses', 'skillzversity-theme' ); ?></a>
	</div>
<?php endif; ?>
