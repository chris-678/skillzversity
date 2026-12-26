<?php
/**
 * Single course landing page.
 *
 * Reads plugin meta: _sv_curriculum (JSON), _sv_price_type,
 * _sv_price / _sv_product_id, _sv_level, _sv_duration,
 * _sv_preview_video, _sv_learning_outcomes, _sv_requirements,
 * _sv_rating / _sv_rating_count.
 *
 * @package Skillzversity_Theme
 */

get_header();

while ( have_posts() ) :
	the_post();
	$course_id   = get_the_ID();
	$price       = svtheme_price_info( $course_id );
	$curriculum  = svtheme_curriculum( $course_id );
	$lessons     = svtheme_lesson_count( $course_id );
	$level       = get_post_meta( $course_id, '_sv_level', true );
	$duration    = get_post_meta( $course_id, '_sv_duration', true );
	$preview     = get_post_meta( $course_id, '_sv_preview_video', true );
	$terms       = get_the_terms( $course_id, 'sv_course_category' );
	$author_id   = (int) get_post_meta( $course_id, '_sv_instructor_id', true );
	if ( ! $author_id ) {
		$author_id = (int) get_the_author_meta( 'ID' );
	}
	$instructor  = get_userdata( $author_id );
	$author_name = $instructor ? $instructor->display_name : get_the_author_meta( 'display_name' );
	$author_bio  = $instructor ? (string) get_user_meta( $author_id, 'description', true ) : get_the_author_meta( 'description' );
	$rating      = (float) get_post_meta( $course_id, '_sv_rating', true );
	$rating_cnt  = (int) get_post_meta( $course_id, '_sv_rating_count', true );
	$enrolled    = (int) get_post_meta( $course_id, '_sv_enrollment_count', true );

	$outcomes_raw = get_post_meta( $course_id, '_sv_learning_outcomes', true );
	$outcomes     = array();
	if ( is_array( $outcomes_raw ) ) {
		$outcomes = $outcomes_raw;
	} elseif ( is_string( $outcomes_raw ) && '' !== trim( $outcomes_raw ) ) {
		$decoded = json_decode( $outcomes_raw, true );
		$outcomes = is_array( $decoded ) ? $decoded : array_filter( array_map( 'trim', explode( "\n", $outcomes_raw ) ) );
	}

	$req_raw      = get_post_meta( $course_id, '_sv_requirements', true );
	$requirements = array();
	if ( is_array( $req_raw ) ) {
		$requirements = $req_raw;
	} elseif ( is_string( $req_raw ) && '' !== trim( $req_raw ) ) {
		$decoded      = json_decode( $req_raw, true );
		$requirements = is_array( $decoded ) ? $decoded : array_filter( array_map( 'trim', explode( "\n", $req_raw ) ) );
	}
	if ( empty( $outcomes ) ) {
		$what_raw = get_post_meta( $course_id, '_sv_what_you_learn', true );
		if ( is_string( $what_raw ) && '' !== trim( $what_raw ) ) {
			$outcomes = array_filter( array_map( 'trim', explode( "
", $what_raw ) ) );
		}
	}
	if ( empty( $outcomes ) && ! empty( $curriculum ) ) {
		foreach ( array_slice( $curriculum, 0, 6 ) as $topic ) {
			$t_title = is_array( $topic ) ? ( $topic['title'] ?? '' ) : '';
			if ( $t_title ) {
				$outcomes[] = sprintf( __( 'Master %s', 'skillzversity-theme' ), $t_title );
			}
		}
	}

	if ( empty( $requirements ) ) {
		$requirements = array(
			__( 'A computer or phone with an internet connection', 'skillzversity-theme' ),
			__( 'No prior experience needed — we start from the foundations', 'skillzversity-theme' ),
			__( 'Curiosity and about 30 minutes a day', 'skillzversity-theme' ),
		);
	}

	/* LMS design settings (Design → Course Page). */
	$sv_layout = 'classic';
	$sv_sidebar = 'right';
	$sv_show_thumb = true;
	$sv_show_instructor = true;
	$sv_content_summary = true;
	$sv_features = array();
	if ( class_exists( 'SV_Settings' ) ) {
		$sv_layout = sanitize_key( (string) SV_Settings::get( 'course_layout', 'classic' ) );
		$sv_layout = in_array( $sv_layout, array( 'classic', 'modern', 'minimal' ), true ) ? $sv_layout : 'classic';
		$sv_sidebar = sanitize_key( (string) SV_Settings::get( 'course_sidebar', 'right' ) );
		$sv_sidebar = in_array( $sv_sidebar, array( 'right', 'left', 'none' ), true ) ? $sv_sidebar : 'right';
		$sv_show_thumb = SV_Settings::bool( 'show_thumbnail', true );
		$sv_show_instructor = SV_Settings::bool( 'show_instructor_info', true );
		$sv_content_summary = SV_Settings::bool( 'content_summary', true );
		$sv_features = SV_Settings::get( 'page_features', array() );
	}
	if ( ! is_array( $sv_features ) || empty( $sv_features ) ) {
		$sv_features = array();
		foreach ( array( 'outcomes', 'curriculum', 'about', 'requirements', 'instructor', 'reviews', 'related' ) as $sv_key ) {
			$sv_features[] = array( 'key' => $sv_key, 'visible' => 1 );
		}
	}

	/* Related courses: same category first, then latest. */
	$related_args = array(
		'post_type'      => 'sv_course',
		'posts_per_page' => 3,
		'post__not_in'   => array( $course_id ),
		'no_found_rows'  => true,
	);
	if ( $terms && ! is_wp_error( $terms ) ) {
		$related_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			array(
				'taxonomy' => 'sv_course_category',
				'field'    => 'term_id',
				'terms'    => wp_list_pluck( $terms, 'term_id' ),
			),
		);
	}
	$related = new WP_Query( $related_args );
	?>

	<section class="course-hero sv-layout-<?php echo esc_attr( $sv_layout ); ?>">
		<div class="wrap">
			<?php svtheme_breadcrumb(); ?>
			<div class="course-hero-grid">
				<div>
					<?php if ( $terms && ! is_wp_error( $terms ) ) : ?>
						<div class="meta-chips" style="margin-top:0">
							<?php foreach ( array_slice( $terms, 0, 2 ) as $term ) : ?>
								<a class="chip" href="<?php echo esc_url( get_term_link( $term ) ); ?>"><?php echo esc_html( $term->name ); ?></a>
							<?php endforeach; ?>
							<?php if ( count( $terms ) > 2 ) : ?>
								<span class="chip"><?php echo esc_html( sprintf( __( '+%d more', 'skillzversity-theme' ), count( $terms ) - 2 ) ); ?></span>
							<?php endif; ?>
							<?php if ( $level ) : ?><span class="chip chip-orange"><?php echo esc_html( svtheme_level_label( $level ) ); ?></span><?php endif; ?>
						</div>
					<?php endif; ?>

					<h1><?php the_title(); ?></h1>
					<?php if ( has_excerpt() ) : ?>
						<p class="lead"><?php echo esc_html( get_the_excerpt() ); ?></p>
					<?php endif; ?>

					<div class="meta-chips">
						<?php svtheme_stars( $course_id ); ?>
						<?php if ( $enrolled > 0 ) : ?>
							<span class="chip chip-neutral"><?php svtheme_icon( 'users' ); ?><?php echo esc_html( sprintf( __( '%s students', 'skillzversity-theme' ), number_format_i18n( $enrolled ) ) ); ?></span>
						<?php endif; ?>
						<?php if ( $lessons > 0 ) : ?>
							<span class="chip chip-neutral"><?php svtheme_icon( 'play' ); ?><?php echo esc_html( sprintf( _n( '%s lesson', '%s lessons', $lessons, 'skillzversity-theme' ), number_format_i18n( $lessons ) ) ); ?></span>
						<?php endif; ?>
						<?php if ( $duration ) : ?>
							<span class="chip chip-neutral"><?php svtheme_icon( 'clock' ); ?><?php echo esc_html( $duration ); ?></span>
						<?php endif; ?>
					</div>

					<div class="course-hero-meta">
						<?php if ( $sv_show_instructor ) : ?><span><?php svtheme_icon( 'users' ); ?><?php echo esc_html( sprintf( __( 'Created by %s', 'skillzversity-theme' ), $author_name ) ); ?></span><?php endif; ?>
						<span><?php svtheme_icon( 'clock' ); ?><?php echo esc_html( sprintf( __( 'Last updated %s', 'skillzversity-theme' ), get_the_modified_date() ) ); ?></span>
						<span><?php svtheme_icon( 'globe' ); ?><?php esc_html_e( 'English', 'skillzversity-theme' ); ?></span>
					</div>
				</div>

				<aside class="price-card" aria-label="<?php esc_attr_e( 'Enrol in this course', 'skillzversity-theme' ); ?>">
					<?php if ( $preview || $sv_show_thumb ) : ?>
					<div class="price-card-media">
						<?php
						if ( $preview ) {
							$embed = wp_oembed_get( $preview );
							if ( $embed ) {
								echo $embed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- oEmbed HTML from WordPress.
							} elseif ( $sv_show_thumb && has_post_thumbnail() ) {
								the_post_thumbnail( 'sv-card', array( 'loading' => 'eager', 'alt' => sprintf( __( '%s course cover', 'skillzversity-theme' ), get_the_title() ) ) );
							}
						} elseif ( has_post_thumbnail() ) {
							the_post_thumbnail( 'sv-card', array( 'loading' => 'eager', 'alt' => sprintf( __( '%s course cover', 'skillzversity-theme' ), get_the_title() ) ) );
						} else {
							echo '<span class="course-thumb-fallback">' . esc_html( svtheme_initials( get_the_title() ) ) . '</span>';
						}
						?>
						<?php if ( $preview ) : ?>
							<span class="preview-badge"><?php svtheme_icon( 'play' ); ?><?php esc_html_e( 'Course preview', 'skillzversity-theme' ); ?></span>
						<?php endif; ?>
					</div>
					<?php endif; ?>
					<div class="price-card-body">
						<div class="price-line">
							<span class="amount"><?php echo wp_kses_post( $price['html'] ); ?></span>
							<?php if ( $price['regular'] ) : ?>
								<span class="was"><?php echo wp_kses_post( $price['regular'] ); ?></span>
								<span class="off"><?php esc_html_e( 'Limited offer', 'skillzversity-theme' ); ?></span>
							<?php endif; ?>
						</div>

						<div class="sv-enroll-wrap">
							<?php
							if ( shortcode_exists( 'sv_enroll_button' ) ) {
								echo do_shortcode( '[sv_enroll_button course_id="' . $course_id . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							} elseif ( shortcode_exists( 'sv_course' ) ) {
								echo do_shortcode( '[sv_course id="' . $course_id . '" enroll_only="1"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							} else {
								$enroll_url = add_query_arg( 'sv_enroll', $course_id, get_permalink() );
								echo '<a class="btn btn-accent btn-lg btn-block" href="' . esc_url( $enroll_url ) . '">' . esc_html__( 'Enrol now', 'skillzversity-theme' ) . '</a>';
							}
							?>
						</div>
						<p class="price-note"><?php esc_html_e( 'Secure checkout · Learn on any device', 'skillzversity-theme' ); ?></p>

						<h3 style="font-size:var(--step-0);margin:0"><?php esc_html_e( 'This course includes', 'skillzversity-theme' ); ?></h3>
						<ul class="includes-list">
							<?php if ( $lessons > 0 ) : ?>
								<li><?php svtheme_icon( 'play' ); ?><?php echo esc_html( sprintf( _n( '%s on-demand lesson', '%s on-demand lessons', $lessons, 'skillzversity-theme' ), number_format_i18n( $lessons ) ) ); ?></li>
							<?php endif; ?>
							<li><?php svtheme_icon( 'spark' ); ?><?php esc_html_e( 'AI help inside every lesson', 'skillzversity-theme' ); ?></li>
							<li><?php svtheme_icon( 'help' ); ?><?php esc_html_e( 'Adaptive quizzes with instant feedback', 'skillzversity-theme' ); ?></li>
							<li><?php svtheme_icon( 'download' ); ?><?php esc_html_e( 'Downloadable resources & project files', 'skillzversity-theme' ); ?></li>
							<li><?php svtheme_icon( 'infinity' ); ?><?php esc_html_e( 'Lifetime access, free updates', 'skillzversity-theme' ); ?></li>
							<li><?php svtheme_icon( 'award' ); ?><?php esc_html_e( 'Certificate of completion', 'skillzversity-theme' ); ?></li>
						</ul>
					</div>
				</aside>
			</div>
		</div>
	</section>

	<div class="wrap course-layout sv-sidebar-<?php echo esc_attr( $sv_sidebar ); ?>">
		<div class="course-main">
			<?php
			foreach ( $sv_features as $sv_feature ) {
				$sv_fkey = isset( $sv_feature['key'] ) ? (string) $sv_feature['key'] : '';
				if ( empty( $sv_feature['visible'] ) ) {
					continue;
				}
				switch ( $sv_fkey ) {
					case 'outcomes':
						if ( ! empty( $outcomes ) && $sv_content_summary ) :
							?>
							<section class="course-section" data-sv-section="outcomes" data-reveal>
								<h2><?php esc_html_e( 'What you will learn', 'skillzversity-theme' ); ?></h2>
								<ul class="learn-grid">
									<?php foreach ( $outcomes as $outcome ) : ?>
										<li><?php svtheme_icon( 'check' ); ?><span><?php echo esc_html( is_array( $outcome ) ? ( $outcome['text'] ?? '' ) : $outcome ); ?></span></li>
									<?php endforeach; ?>
								</ul>
							</section>
							<?php
						endif;
						break;

					case 'curriculum':
						if ( ! empty( $curriculum ) ) :
							?>
							<section class="course-section" data-sv-section="curriculum" data-reveal>
								<h2><?php esc_html_e( 'Course curriculum', 'skillzversity-theme' ); ?></h2>
								<p style="color:var(--muted);margin-top:-.6rem">
									<?php
									printf(
										/* translators: 1: topic count, 2: lesson count. */
										esc_html( _n( '%1$s topic', '%1$s topics', count( $curriculum ), 'skillzversity-theme' ) . ' · ' . _n( '%2$s lesson', '%2$s lessons', $lessons, 'skillzversity-theme' ) ),
										esc_html( number_format_i18n( count( $curriculum ) ) ),
										esc_html( number_format_i18n( $lessons ) )
									);
									?>
								</p>
								<div class="curriculum" data-curriculum>
									<?php foreach ( $curriculum as $t_idx => $topic ) : ?>
										<details class="curriculum-topic" <?php echo 0 === $t_idx ? 'open' : ''; ?>>
											<summary>
												<span><?php echo esc_html( $topic['title'] ?? sprintf( __( 'Topic %s', 'skillzversity-theme' ), $t_idx + 1 ) ); ?></span>
												<span class="topic-count">
													<?php
													$tc = isset( $topic['lessons'] ) && is_array( $topic['lessons'] ) ? count( $topic['lessons'] ) : 0;
													echo esc_html( sprintf( _n( '%s lesson', '%s lessons', $tc, 'skillzversity-theme' ), number_format_i18n( $tc ) ) );
													?>
												</span>
												<span class="faq-chev"><?php svtheme_icon( 'chev-d' ); ?></span>
											</summary>
											<?php if ( ! empty( $topic['lessons'] ) && is_array( $topic['lessons'] ) ) : ?>
												<ul class="lesson-list">
													<?php foreach ( $topic['lessons'] as $lesson ) : ?>
														<?php
														$l_title = is_array( $lesson ) ? ( $lesson['title'] ?? __( 'Lesson', 'skillzversity-theme' ) ) : (string) $lesson;
														$l_type  = is_array( $lesson ) ? ( $lesson['type'] ?? 'video' ) : 'video';
														$l_dur   = is_array( $lesson ) ? ( $lesson['duration'] ?? '' ) : '';
														$l_free  = is_array( $lesson ) && ! empty( $lesson['preview'] );
														$l_icon  = 'quiz' === $l_type ? 'help' : ( 'text' === $l_type ? 'file' : 'play' );
														?>
														<li>
															<span class="lesson-ic"><?php svtheme_icon( $l_icon ); ?></span>
															<span><?php echo esc_html( $l_title ); ?></span>
															<?php if ( $l_free ) : ?><span class="lesson-free"><?php esc_html_e( 'Preview', 'skillzversity-theme' ); ?></span><?php endif; ?>
															<?php if ( $l_dur ) : ?><span class="lesson-dur"><?php echo esc_html( $l_dur ); ?></span><?php endif; ?>
														</li>
													<?php endforeach; ?>
												</ul>
											<?php endif; ?>
										</details>
									<?php endforeach; ?>
								</div>
							</section>
							<?php
						endif;
						break;

					case 'about':
						?>
						<section class="course-section" data-sv-section="about" data-reveal>
							<h2><?php esc_html_e( 'About this course', 'skillzversity-theme' ); ?></h2>
							<div class="prose"><?php the_content(); ?></div>
						</section>
						<?php
						break;

					case 'requirements':
						?>
						<section class="course-section" data-sv-section="requirements" data-reveal>
							<h2><?php esc_html_e( 'Requirements', 'skillzversity-theme' ); ?></h2>
							<ul class="req-list">
								<?php foreach ( $requirements as $req ) : ?>
									<li><?php echo esc_html( is_array( $req ) ? ( $req['text'] ?? '' ) : $req ); ?></li>
								<?php endforeach; ?>
							</ul>
						</section>
						<?php
						break;

					case 'instructor':
						if ( $sv_show_instructor ) :
							?>
							<section class="course-section" data-sv-section="instructor" data-reveal>
								<h2><?php esc_html_e( 'Meet your instructor', 'skillzversity-theme' ); ?></h2>
								<div class="instructor-card">
									<?php echo get_avatar( $author_id, 160, '', $author_name, array( 'loading' => 'lazy' ) ); ?>
									<div style="flex:1;min-width:14rem">
										<h3><?php echo esc_html( $author_name ); ?></h3>
										<p class="role"><?php esc_html_e( 'Skillzversity Instructor', 'skillzversity-theme' ); ?></p>
										<?php if ( $author_bio ) : ?>
											<p><?php echo esc_html( $author_bio ); ?></p>
										<?php else : ?>
											<p><?php esc_html_e( 'An industry practitioner who teaches the way they wish they had been taught — practical, honest and project-first.', 'skillzversity-theme' ); ?></p>
										<?php endif; ?>
									</div>
								</div>
							</section>
							<?php
						endif;
						break;

					case 'reviews':
						?>
						<section class="course-section" data-sv-section="reviews" data-reveal>
							<h2><?php esc_html_e( 'Student reviews', 'skillzversity-theme' ); ?></h2>
							<?php if ( shortcode_exists( 'sv_course_reviews' ) ) : // Phase 2B reviews (guarded). ?>
								<?php echo do_shortcode( '[sv_course_reviews course_id="' . $course_id . '" heading="0"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php else : ?>
							<?php if ( $rating > 0 ) : ?>
								<div class="rating-summary">
									<span class="rating-big"><?php echo esc_html( number_format_i18n( $rating, 1 ) ); ?></span>
									<span>
										<?php svtheme_stars( $course_id, false ); ?>
										<span style="display:block;color:var(--muted);font-size:var(--step--1)">
											<?php echo esc_html( sprintf( _n( 'Based on %s review', 'Based on %s reviews', max( 1, $rating_cnt ), 'skillzversity-theme' ), number_format_i18n( max( 1, $rating_cnt ) ) ) ); ?>
										</span>
									</span>
								</div>
							<?php endif; ?>
							<?php
							if ( comments_open() || get_comments_number() ) {
								comments_template();
							} elseif ( 0.0 === $rating ) {
								echo '<div class="empty-state"><div class="empty-ic">';
								svtheme_icon( 'users' );
								echo '</div><h3>' . esc_html__( 'Be the first to review', 'skillzversity-theme' ) . '</h3><p>' . esc_html__( 'Enrol, complete the course, and share what it did for your career.', 'skillzversity-theme' ) . '</p></div>';
							}
							?>
							<?php endif; ?>
						</section>
						<?php
						break;

					case 'related':
						if ( $related->have_posts() ) :
							?>
							<section class="course-section" data-sv-section="related" data-reveal>
								<h2><?php esc_html_e( 'You may also like', 'skillzversity-theme' ); ?></h2>
								<div class="course-grid">
									<?php
									while ( $related->have_posts() ) {
										$related->the_post();
										svtheme_course_card( get_the_ID() );
									}
									wp_reset_postdata();
									?>
								</div>
							</section>
							<?php
						endif;
						break;
				}
			}
			?>
		</div>

		<?php if ( 'none' !== $sv_sidebar ) : ?>
		<aside aria-label="<?php esc_attr_e( 'Course summary', 'skillzversity-theme' ); ?>">
			<div class="sv-panel course-side-enroll" style="position:sticky;top:calc(var(--header-h) + 1.25rem)">
				<div class="price-line">
					<span class="amount"><?php echo wp_kses_post( $price['html'] ); ?></span>
					<?php if ( $price['regular'] ) : ?><span class="was"><?php echo wp_kses_post( $price['regular'] ); ?></span><?php endif; ?>
				</div>
				<?php
				if ( shortcode_exists( 'sv_enroll_button' ) ) {
					echo do_shortcode( '[sv_enroll_button course_id="' . $course_id . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				?>
				<p class="price-note"><?php esc_html_e( 'Secure checkout · Learn on any device', 'skillzversity-theme' ); ?></p>
			</div>
			<div class="sv-panel" style="margin-top:var(--s-4)">
				<h3><?php esc_html_e( 'At a glance', 'skillzversity-theme' ); ?></h3>
				<ul class="includes-list">
					<?php if ( $level ) : ?><li><?php svtheme_icon( 'chart' ); ?><?php echo esc_html( sprintf( __( 'Level: %s', 'skillzversity-theme' ), svtheme_level_label( $level ) ) ); ?></li><?php endif; ?>
					<?php if ( $lessons > 0 ) : ?><li><?php svtheme_icon( 'play' ); ?><?php echo esc_html( sprintf( _n( '%s lesson', '%s lessons', $lessons, 'skillzversity-theme' ), number_format_i18n( $lessons ) ) ); ?></li><?php endif; ?>
					<?php if ( $duration ) : ?><li><?php svtheme_icon( 'clock' ); ?><?php echo esc_html( $duration ); ?></li><?php endif; ?>
					<li><?php svtheme_icon( 'shield' ); ?><?php esc_html_e( 'Certificate on completion', 'skillzversity-theme' ); ?></li>
					<li><?php svtheme_icon( 'spark' ); ?><?php esc_html_e( 'AI help & adaptive quizzes included', 'skillzversity-theme' ); ?></li>
				</ul>
			</div>
		</aside>
		<?php endif; ?>
	</div>

	<div class="course-mobile-bar" role="region" aria-label="<?php esc_attr_e( 'Enrol in this course', 'skillzversity-theme' ); ?>">
		<div class="course-mobile-bar-price"><?php echo wp_kses_post( $price['html'] ); ?><?php if ( $price['regular'] ) : ?> <span class="was"><?php echo wp_kses_post( $price['regular'] ); ?></span><?php endif; ?></div>
		<div class="course-mobile-bar-cta">
			<?php
			if ( shortcode_exists( 'sv_enroll_button' ) ) {
				echo do_shortcode( '[sv_enroll_button course_id="' . $course_id . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			?>
		</div>
	</div>

<?php
endwhile;

get_footer();
