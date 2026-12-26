<?php
/**
 * Front page: hero, live stats, categories, featured courses,
 * why-us, productivity band, testimonials, instructor CTA, FAQ.
 *
 * @package Skillzversity_Theme
 */

get_header();

$courses_url = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );
$stats       = svtheme_stats();

$featured = new WP_Query(
	array(
		'post_type'           => 'sv_course',
		'posts_per_page'      => 6,
		'post_status'         => 'publish',
		'ignore_sticky_posts' => true,
		'orderby'             => 'date',
		'order'               => 'DESC',
		'no_found_rows'       => true,
	)
);

$cat_terms = get_terms(
	array(
		'taxonomy'   => 'sv_course_category',
		'hide_empty' => false,
		'orderby'    => 'count',
		'order'      => 'DESC',
		'number'     => 8,
	)
);

$cat_icons = array( 'spark', 'chart', 'globe', 'book', 'users', 'award', 'shield', 'file' );
?>

<section class="hero">
	<div class="wrap hero-grid">
		<div data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'AI · Data · Digital Skills', 'skillzversity-theme' ); ?></span>
			<h1>
				<?php esc_html_e( 'Learn the skills', 'skillzversity-theme' ); ?>
				<span class="grad-text"><?php esc_html_e( 'the future pays for.', 'skillzversity-theme' ); ?></span>
			</h1>
			<p class="lead"><?php esc_html_e( 'Practical, project-based courses in AI, Data Analytics and digital marketing — taught by real instructors who show you how to put AI to work, with projects that prove it and certificates that open doors.', 'skillzversity-theme' ); ?></p>
			<div class="hero-ctas">
				<a class="btn btn-accent btn-lg" href="<?php echo esc_url( $courses_url ); ?>">
					<?php esc_html_e( 'Explore courses', 'skillzversity-theme' ); ?> <?php svtheme_icon( 'arrow-r' ); ?>
				</a>
				<a class="btn btn-ghost btn-lg" href="<?php echo esc_url( home_url( '/#instructors' ) ); ?>"><?php esc_html_e( 'Meet your instructors', 'skillzversity-theme' ); ?></a>
			</div>
			<div class="hero-proof">
				<span class="avatar-stack" aria-hidden="true">
					<span style="background:#0B3DFF">AO</span>
					<span style="background:#FF7A00">MK</span>
					<span style="background:#0E9F6E">JT</span>
					<span style="background:#7C3AED">SR</span>
				</span>
				<span>
					<span class="stars" aria-hidden="true">
						<?php for ( $i = 0; $i < 5; $i++ ) : ?>
							<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.6l2.9 5.9 6.5.9-4.7 4.6 1.1 6.5L12 17.4l-5.8 3.1 1.1-6.5L2.6 9.4l6.5-.9z"/></svg>
						<?php endfor; ?>
					</span>
					<?php
					if ( $stats['students'] > 0 ) {
						printf(
							/* translators: %s: learner count. */
							esc_html__( 'Joined by %s registered learners building real careers.', 'skillzversity-theme' ),
							esc_html( number_format_i18n( $stats['students'] ) )
						);
					} else {
						esc_html_e( 'Built for learners building real careers.', 'skillzversity-theme' );
					}
					?>
				</span>
			</div>
		</div>

		<div class="hero-visual" data-reveal="2" aria-hidden="true">
			<div class="hero-float float-a">
				<span class="float-ic" style="background:var(--grad-accent)"><?php svtheme_icon( 'spark' ); ?></span>
				<span><b><?php esc_html_e( 'AI Workflows', 'skillzversity-theme' ); ?></b><small><?php esc_html_e( 'Automate the busywork', 'skillzversity-theme' ); ?></small></span>
			</div>
			<div class="hero-card">
				<span class="chip"><?php esc_html_e( 'Data Analytics', 'skillzversity-theme' ); ?></span>
				<h3><?php esc_html_e( 'From raw data to decisions', 'skillzversity-theme' ); ?></h3>
				<p style="color:var(--muted);font-size:var(--step--1);margin-bottom:var(--s-3)"><?php esc_html_e( 'Your progress this week', 'skillzversity-theme' ); ?></p>
				<div class="progress-track" style="margin-bottom:.6rem"><div class="progress-fill" style="width:72%"></div></div>
				<div style="display:flex;justify-content:space-between;font-size:var(--step--2);color:var(--muted);font-weight:650;margin-bottom:var(--s-3)">
					<span><?php esc_html_e( 'Module 4 · Visualisation', 'skillzversity-theme' ); ?></span><span>72%</span>
				</div>
				<div class="progress-track" style="margin-bottom:.6rem"><div class="progress-fill orange" style="width:45%"></div></div>
				<div style="display:flex;justify-content:space-between;font-size:var(--step--2);color:var(--muted);font-weight:650">
					<span><?php esc_html_e( 'Weekly goal', 'skillzversity-theme' ); ?></span><span>45%</span>
				</div>
			</div>
			<div class="hero-float float-b">
				<span class="float-ic" style="background:var(--grad-brand)"><?php svtheme_icon( 'award' ); ?></span>
				<span><b><?php esc_html_e( 'Certificate ready', 'skillzversity-theme' ); ?></b><small><?php esc_html_e( 'Share it anywhere', 'skillzversity-theme' ); ?></small></span>
			</div>
		</div>
	</div>
</section>

<section class="stats-strip" aria-label="<?php esc_attr_e( 'Skillzversity in numbers', 'skillzversity-theme' ); ?>">
	<div class="wrap stats-grid">
		<div class="stat" data-reveal>
			<b><?php echo esc_html( $stats['courses'] > 0 ? number_format_i18n( $stats['courses'] ) : '—' ); ?><span class="plus">+</span></b>
			<span><?php esc_html_e( 'Expert-led courses', 'skillzversity-theme' ); ?></span>
		</div>
		<div class="stat" data-reveal="2">
			<b><?php echo esc_html( $stats['lessons'] > 0 ? number_format_i18n( $stats['lessons'] ) : '—' ); ?><span class="plus">+</span></b>
			<span><?php esc_html_e( 'Bite-size lessons', 'skillzversity-theme' ); ?></span>
		</div>
		<div class="stat" data-reveal="3">
			<b><?php echo esc_html( $stats['students'] > 0 ? number_format_i18n( $stats['students'] ) : '—' ); ?><span class="plus">+</span></b>
			<span><?php esc_html_e( 'Learners enrolled', 'skillzversity-theme' ); ?></span>
		</div>
		<div class="stat" data-reveal="4">
			<b><?php echo esc_html( $stats['instructors'] > 0 ? number_format_i18n( $stats['instructors'] ) : '—' ); ?><span class="plus">+</span></b>
			<span><?php esc_html_e( 'Industry instructors', 'skillzversity-theme' ); ?></span>
		</div>
	</div>
</section>

<?php if ( $cat_terms && ! is_wp_error( $cat_terms ) ) : ?>
<section class="section" id="categories">
	<div class="wrap">
		<div class="section-head" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'Browse by path', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Find your', 'skillzversity-theme' ); ?> <span class="serif-accent"><?php esc_html_e( 'direction', 'skillzversity-theme' ); ?></span></h2>
			<p><?php esc_html_e( 'Every category is a complete path — start at zero, finish job-ready.', 'skillzversity-theme' ); ?></p>
		</div>
		<div class="grid grid-4">
			<?php foreach ( $cat_terms as $idx => $term ) : ?>
				<a class="cat-card" href="<?php echo esc_url( get_term_link( $term ) ); ?>" data-reveal="<?php echo esc_attr( (string) ( ( $idx % 4 ) + 1 ) ); ?>">
					<span class="cat-ic"><?php svtheme_icon( $cat_icons[ $idx % count( $cat_icons ) ] ); ?></span>
					<h3><?php echo esc_html( $term->name ); ?></h3>
					<span>
						<?php
						printf(
							/* translators: %s: course count. */
							esc_html( _n( '%s course', '%s courses', (int) $term->count, 'skillzversity-theme' ) ),
							esc_html( number_format_i18n( (int) $term->count ) )
						);
						?>
					</span>
					<span class="cat-go"><?php esc_html_e( 'Explore', 'skillzversity-theme' ); ?> →</span>
				</a>
			<?php endforeach; ?>
		</div>
	</div>
</section>
<?php endif; ?>

<section class="section" id="courses" style="background:var(--surface);border-block:1px solid var(--line)">
	<div class="wrap">
		<div class="section-head" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'Featured courses', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Start learning', 'skillzversity-theme' ); ?> <span class="grad-text"><?php esc_html_e( 'today', 'skillzversity-theme' ); ?></span></h2>
			<p><?php esc_html_e( 'Hand-picked, project-based courses. Learn by building, not just watching.', 'skillzversity-theme' ); ?></p>
			<p><?php
				$sv_excel  = get_page_by_path( 'data-analysis-with-microsoft-excel', OBJECT, 'sv_course' );
				$sv_powerbi = get_page_by_path( 'business-intelligence-with-power-bi', OBJECT, 'sv_course' );
				if ( $sv_excel && $sv_powerbi ) {
					printf(
						/* translators: 1: Excel course link, 2: Power BI course link */
						wp_kses_post( __( 'New here? Start with %1$s for spreadsheet-first analysis, or %2$s for dashboards and reporting.', 'skillzversity-theme' ) ),
						'<a href="' . esc_url( get_permalink( $sv_excel ) ) . '">' . esc_html__( 'Data Analysis with Microsoft Excel', 'skillzversity-theme' ) . '</a>',
						'<a href="' . esc_url( get_permalink( $sv_powerbi ) ) . '">' . esc_html__( 'Business Intelligence with Power BI', 'skillzversity-theme' ) . '</a>'
					);
				}
			?></p>
		</div>

		<?php if ( $featured->have_posts() ) : ?>
			<div class="course-grid">
				<?php
				$i = 0;
				while ( $featured->have_posts() ) :
					$featured->the_post();
					$i++;
					echo '<div data-reveal="' . esc_attr( (string) ( ( ( $i - 1 ) % 3 ) + 1 ) ) . '">';
					svtheme_course_card( get_the_ID() );
					echo '</div>';
				endwhile;
				wp_reset_postdata();
				?>
			</div>
			<p style="text-align:center;margin-top:var(--s-5)">
				<a class="btn btn-primary btn-lg" href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'View all courses', 'skillzversity-theme' ); ?> <?php svtheme_icon( 'arrow-r' ); ?></a>
			</p>
		<?php elseif ( shortcode_exists( 'sv_courses' ) ) : ?>
			<?php echo do_shortcode( '[sv_courses]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<?php else : ?>
			<div class="empty-state" data-reveal>
				<div class="empty-ic"><?php svtheme_icon( 'book' ); ?></div>
				<h3><?php esc_html_e( 'Courses are on their way', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'New courses are being prepared. Join the newsletter below and be first to know when they land.', 'skillzversity-theme' ); ?></p>
				<a class="btn btn-primary" href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'Browse the catalogue', 'skillzversity-theme' ); ?></a>
			</div>
		<?php endif; ?>
	</div>
</section>

<section class="section" id="why">
	<div class="wrap">
		<div class="section-head center" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'Why Skillzversity', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Built for outcomes,', 'skillzversity-theme' ); ?> <span class="serif-accent"><?php esc_html_e( 'not watch-time', 'skillzversity-theme' ); ?></span></h2>
			<p><?php esc_html_e( 'Everything here exists to move you from where you are to the career you’re aiming for.', 'skillzversity-theme' ); ?></p>
		</div>
		<div class="grid grid-3">
			<article class="feature-card" data-reveal>
				<div class="feature-ic"><?php svtheme_icon( 'users' ); ?></div>
				<h3><?php esc_html_e( 'Real instructors, practical workflows', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Learn from practitioners who do this work every day. They show you exactly how to apply AI and data to real tasks — reports, dashboards, campaigns, automations — step by step.', 'skillzversity-theme' ); ?></p>
			</article>
			<article class="feature-card" data-reveal="2">
				<div class="feature-ic orange"><?php svtheme_icon( 'chart' ); ?></div>
				<h3><?php esc_html_e( 'Projects, not just videos', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Every course ends with portfolio-ready work — dashboards, campaigns, automations — so you finish with proof, not just notes.', 'skillzversity-theme' ); ?></p>
			</article>
			<article class="feature-card" data-reveal="3">
				<div class="feature-ic"><?php svtheme_icon( 'award' ); ?></div>
				<h3><?php esc_html_e( 'Certificates employers trust', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Pass the final assessment and earn a verifiable certificate you can share on LinkedIn and attach to applications.', 'skillzversity-theme' ); ?></p>
			</article>
			<article class="feature-card" data-reveal>
				<div class="feature-ic orange"><?php svtheme_icon( 'globe' ); ?></div>
				<h3><?php esc_html_e( 'Learn from anywhere', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Phone, tablet or laptop — your progress syncs everywhere. Download lessons and keep learning on the move.', 'skillzversity-theme' ); ?></p>
			</article>
			<article class="feature-card" data-reveal="2">
				<div class="feature-ic"><?php svtheme_icon( 'infinity' ); ?></div>
				<h3><?php esc_html_e( 'Lifetime access', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Pay once, learn forever. Courses are updated as tools evolve, and your access never expires.', 'skillzversity-theme' ); ?></p>
			</article>
			<article class="feature-card" data-reveal="3">
				<div class="feature-ic orange"><?php svtheme_icon( 'users' ); ?></div>
				<h3><?php esc_html_e( 'A community that shows up', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Learn alongside ambitious peers, share wins, get feedback on your projects and stay accountable.', 'skillzversity-theme' ); ?></p>
			</article>
				<article class="feature-card" data-reveal>
					<div class="feature-ic"><?php svtheme_icon( 'spark' ); ?></div>
					<h3><?php esc_html_e( 'AI help when you’re stuck', 'skillzversity-theme' ); ?></h3>
					<p><?php esc_html_e( 'Between lessons, an AI assistant answers questions in plain language so you never stay blocked.', 'skillzversity-theme' ); ?></p>
				</article>
		</div>
	</div>
</section>

<section class="section" id="career-tools" style="padding-top:0">
	<div class="wrap">
		<div class="section-head center" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'Career Tools', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Free tools for your', 'skillzversity-theme' ); ?> <span class="serif-accent"><?php esc_html_e( 'next role', 'skillzversity-theme' ); ?></span></h2>
			<p><?php esc_html_e( 'Career tools built by Skillzversity — free to try, honest by design. Nothing invented, ever.', 'skillzversity-theme' ); ?></p>
		</div>
		<div class="grid grid-3">
			<article class="feature-card" data-reveal>
				<div class="feature-ic orange"><?php svtheme_icon( 'spark' ); ?></div>
				<h3><?php esc_html_e( 'AI Resume Builder', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Turn your CV into a global resume matched to a real job description — honest ATS score before and after, stronger bullets from your real numbers, and real jobs that fit you. Free to try, no account needed.', 'skillzversity-theme' ); ?></p>
				<p style="margin-top:var(--s-3)"><a class="btn btn-accent" href="<?php echo esc_url( home_url( '/tools/resume-builder/' ) ); ?>"><?php esc_html_e( 'Try the AI Resume Builder', 'skillzversity-theme' ); ?> <?php svtheme_icon( 'arrow-r' ); ?></a></p>
			</article>
			<article class="feature-card" data-reveal="2">
				<div class="feature-ic"><?php svtheme_icon( 'chart' ); ?></div>
				<h3><?php esc_html_e( 'Interview Studio, Job Tracker and Career Agent', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Practise interviews with honest grading, track applications with an honest match score, and let the Career Agent watch job boards for roles that fit you. All four tools are live and free to try.', 'skillzversity-theme' ); ?></p>
				<p style="margin-top:var(--s-3)"><a class="btn btn-ghost" href="<?php echo esc_url( home_url( '/career-tools/' ) ); ?>"><?php esc_html_e( 'Explore Career Tools', 'skillzversity-theme' ); ?> <?php svtheme_icon( 'arrow-r' ); ?></a></p>
			</article>
		</div>
	</div>
</section>

<section class="section" id="ai" style="padding-top:0">
	<div class="wrap">
		<div class="ai-band" data-reveal>
			<span class="eyebrow" style="color:#FFB37A"><?php esc_html_e( 'AI + data, applied', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Tools that help you', 'skillzversity-theme' ); ?> <?php esc_html_e( 'get work done.', 'skillzversity-theme' ); ?></h2>
			<p class="lead"><?php esc_html_e( 'Every course pairs instructor-led teaching with practical AI and data tools — so you practise on real tasks, not theory. Included in every course, at no extra cost.', 'skillzversity-theme' ); ?></p>
			<div class="ai-grid">
				<article class="ai-item">
					<div class="feature-ic"><?php svtheme_icon( 'spark' ); ?></div>
					<h3><?php esc_html_e( 'AI workflows', 'skillzversity-theme' ); ?></h3>
					<p><?php esc_html_e( 'Automate reports, clean data, draft content and speed up analysis — with the same AI tools your instructor uses on real projects.', 'skillzversity-theme' ); ?></p>
				</article>
				<article class="ai-item">
					<div class="feature-ic"><?php svtheme_icon( 'help' ); ?></div>
					<h3><?php esc_html_e( 'Practice that sticks', 'skillzversity-theme' ); ?></h3>
					<p><?php esc_html_e( 'Short quizzes after each lesson, with instant feedback that explains the “why” — so mistakes become progress.', 'skillzversity-theme' ); ?></p>
				</article>
				<article class="ai-item">
					<div class="feature-ic"><?php svtheme_icon( 'chart' ); ?></div>
					<h3><?php esc_html_e( 'Smart learning paths', 'skillzversity-theme' ); ?></h3>
					<p><?php esc_html_e( 'Tell us your goal and get a sequenced path across courses — no guessing what to learn next.', 'skillzversity-theme' ); ?></p>
				</article>
			</div>
			<p style="margin-top:var(--s-4)">
				<a class="btn btn-light btn-lg" href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'See it in a course', 'skillzversity-theme' ); ?> <?php svtheme_icon( 'arrow-r' ); ?></a>
			</p>
		</div>
	</div>
</section>

<section class="section" style="padding-top:0">
	<div class="wrap">
		<div class="section-head center" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'Learner stories', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Real people,', 'skillzversity-theme' ); ?> <span class="serif-accent"><?php esc_html_e( 'real momentum', 'skillzversity-theme' ); ?></span></h2>
		</div>
		<div class="grid grid-3">
			<?php
			$testimonials = array(
				array(
					'quote' => __( 'I went from spreadsheets I was afraid to touch to building dashboards my manager now shares with clients. My instructor broke every step down until it clicked — and I now automate the weekly report with AI.', 'skillzversity-theme' ),
					'name'  => 'Amara O.',
					'role'  => __( 'Data Analytics graduate', 'skillzversity-theme' ),
					'color' => '#0B3DFF',
				),
				array(
					'quote' => __( 'The projects are the difference. I finished with a portfolio of real campaigns, and that portfolio is what got me my first digital marketing role.', 'skillzversity-theme' ),
					'name'  => 'Michael K.',
					'role'  => __( 'Digital Marketing graduate', 'skillzversity-theme' ),
					'color' => '#FF7A00',
				),
				array(
					'quote' => __( 'As a busy parent I learn in 20-minute bursts. Progress syncs to my phone, quizzes keep me honest, and I finally finished a course — certificate and all.', 'skillzversity-theme' ),
					'name'  => 'Sarah R.',
					'role'  => __( 'AI Tools graduate', 'skillzversity-theme' ),
					'color' => '#0E9F6E',
				),
			);
			foreach ( $testimonials as $idx => $t ) :
				?>
				<figure class="testimonial" data-reveal="<?php echo esc_attr( (string) ( $idx + 1 ) ); ?>">
					<span class="stars" aria-hidden="true">
						<?php for ( $i = 0; $i < 5; $i++ ) : ?>
							<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.6l2.9 5.9 6.5.9-4.7 4.6 1.1 6.5L12 17.4l-5.8 3.1 1.1-6.5L2.6 9.4l6.5-.9z"/></svg>
						<?php endfor; ?>
					</span>
					<blockquote><?php echo esc_html( $t['quote'] ); ?></blockquote>
					<figcaption>
						<span class="person-avatar" style="background:<?php echo esc_attr( $t['color'] ); ?>" aria-hidden="true"><?php echo esc_html( svtheme_initials( $t['name'] ) ); ?></span>
						<span><b><?php echo esc_html( $t['name'] ); ?></b><small><?php echo esc_html( $t['role'] ); ?></small></span>
					</figcaption>
				</figure>
				<?php
			endforeach;
			?>
		</div>
	</div>
</section>

<?php if ( ( ! class_exists( 'SV_Settings' ) || SV_Settings::bool( 'featured_instructors', true ) ) && shortcode_exists( 'sv_instructors' ) ) : ?>
<section class="section" id="instructors" style="padding-top:0">
	<div class="wrap">
		<div class="section-head" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'Learn from experts', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Meet your instructors', 'skillzversity-theme' ); ?></h2>
			<p><?php esc_html_e( 'Practitioners who use AI and data in real work every day — and show you exactly how to do the same.', 'skillzversity-theme' ); ?></p>
		</div>
		<?php echo do_shortcode( '[sv_instructors limit="8"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped internally. ?>
	</div>
</section>
<?php endif; ?>

<?php if ( ! class_exists( 'SV_Settings_Enforcement' ) || SV_Settings_Enforcement::applications_open() ) : ?>
<?php if ( shortcode_exists( 'sv_reviews_slider' ) ) : ?>
<section class="section" id="reviews" style="padding-top:0">
	<div class="section-head center" data-reveal>
		<span class="eyebrow"><?php esc_html_e( 'Student reviews', 'skillzversity-theme' ); ?></span>
		<h2><?php esc_html_e( 'What our students say', 'skillzversity-theme' ); ?></h2>
		<p><?php esc_html_e( 'Real reviews from Skillzversity students who finished their courses.', 'skillzversity-theme' ); ?></p>
	</div>
	<?php echo do_shortcode( '[sv_reviews_slider limit="10"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped internally. ?>
</section>
<?php endif; ?>

<section class="section" id="teach" style="padding-top:0">
	<div class="wrap">
		<div class="grid grid-2" style="align-items:center">
			<div data-reveal>
				<span class="eyebrow"><?php esc_html_e( 'Teach on Skillzversity', 'skillzversity-theme' ); ?></span>
				<h2><?php esc_html_e( 'Share what you know.', 'skillzversity-theme' ); ?> <span class="grad-text"><?php esc_html_e( 'Earn from it.', 'skillzversity-theme' ); ?></span></h2>
				<p class="lead"><?php esc_html_e( 'Turn your expertise into a course with our instructor studio — curriculum builder, AI quiz generation and student analytics included.', 'skillzversity-theme' ); ?></p>
				<ul class="includes-list" style="margin-bottom:var(--s-4)">
					<li><?php svtheme_icon( 'check' ); ?><?php esc_html_e( 'Guided course builder — no tech skills needed', 'skillzversity-theme' ); ?></li>
					<li><?php svtheme_icon( 'check' ); ?><?php esc_html_e( 'AI generates quizzes and lesson summaries for you', 'skillzversity-theme' ); ?></li>
					<li><?php svtheme_icon( 'check' ); ?><?php esc_html_e( 'Transparent earnings dashboard, paid monthly', 'skillzversity-theme' ); ?></li>
				</ul>
				<a class="btn btn-primary btn-lg" href="<?php echo esc_url( apply_filters( 'sv_become_instructor_url', home_url( '/teach/' ) ) ); ?>"><?php echo esc_html( apply_filters( 'sv_become_instructor_text', __( 'Become an instructor', 'skillzversity-theme' ) ) ); ?> <?php svtheme_icon( 'arrow-r' ); ?></a>
			</div>
			<div class="feature-card" data-reveal="2" style="padding:var(--s-5)">
				<div class="feature-ic orange"><?php svtheme_icon( 'users' ); ?></div>
				<h3><?php esc_html_e( 'Your classroom, worldwide', 'skillzversity-theme' ); ?></h3>
				<p><?php esc_html_e( 'Instructors keep creative control of their courses while Skillzversity handles hosting, payments, certificates and the AI layer. You teach; we run the platform.', 'skillzversity-theme' ); ?></p>
				<p style="margin-top:var(--s-3)"><span class="chip chip-orange"><?php esc_html_e( 'Applications open', 'skillzversity-theme' ); ?></span></p>
			</div>
		</div>
	</div>
</section>
<?php endif; ?>

<section class="section" id="faq" style="background:var(--surface);border-block:1px solid var(--line)">
	<div class="wrap">
		<div class="section-head center" data-reveal>
			<span class="eyebrow"><?php esc_html_e( 'FAQ', 'skillzversity-theme' ); ?></span>
			<h2><?php esc_html_e( 'Questions,', 'skillzversity-theme' ); ?> <span class="serif-accent"><?php esc_html_e( 'answered', 'skillzversity-theme' ); ?></span></h2>
		</div>
		<div class="faq-list" data-faq>
			<?php
			$faqs = array(
				array(
					'q' => __( 'Do I need experience to start?', 'skillzversity-theme' ),
					'a' => __( 'No. Every path starts with a foundations course written for complete beginners, taught step by step by real instructors — with AI help between lessons whenever a concept needs a second explanation.', 'skillzversity-theme' ),
				),
				array(
					'q' => __( 'What support do I get between lessons?', 'skillzversity-theme' ),
					'a' => __( 'Your instructor leads every lesson. Between lessons, an AI assistant inside the course answers questions in plain language using that lesson’s material, gives worked examples, and can quiz you on the spot — so you never stay blocked.', 'skillzversity-theme' ),
				),
				array(
					'q' => __( 'Do I get a certificate?', 'skillzversity-theme' ),
					'a' => __( 'Yes. Complete the lessons and pass the final assessment to earn a verifiable Skillzversity certificate you can download and share.', 'skillzversity-theme' ),
				),
				array(
					'q' => __( 'Can I learn on my phone?', 'skillzversity-theme' ),
					'a' => __( 'Absolutely. The learning player is fully responsive, your progress syncs across devices, and you can pick up exactly where you left off.', 'skillzversity-theme' ),
				),
				array(
					'q' => __( 'What if a course is not for me?', 'skillzversity-theme' ),
					'a' => __( 'Start with a free preview lesson on any course page. Paid courses include a satisfaction guarantee — see the course page for details before you enrol.', 'skillzversity-theme' ),
				),
			);
			foreach ( $faqs as $faq ) :
				?>
				<details class="faq-item">
					<summary><?php echo esc_html( $faq['q'] ); ?><span class="faq-chev"><?php svtheme_icon( 'chev-d' ); ?></span></summary>
					<div class="faq-body"><p><?php echo esc_html( $faq['a'] ); ?></p></div>
				</details>
				<?php
			endforeach;
			?>
		</div>
	</div>
</section>

<section class="section">
	<div class="wrap">
		<div class="cta-band" data-reveal>
			<h2><?php esc_html_e( 'Your future skill is one course away.', 'skillzversity-theme' ); ?></h2>
			<p><?php esc_html_e( 'Join Skillzversity today and learn from real instructors how to put AI and data to work — at your pace, on your schedule.', 'skillzversity-theme' ); ?></p>
			<a class="btn btn-accent btn-lg" href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'Start Learning', 'skillzversity-theme' ); ?> <?php svtheme_icon( 'arrow-r' ); ?></a>
		</div>
	</div>
</section>

<?php
get_footer();
