import pathlib

p = pathlib.Path('/home/elajremo/public_html/staging/wp-content/plugins/skillzversity-lms/templates/learn.php')
s = p.read_text()
old = "if ( $sv_course ) {\n\t// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode renderer escapes internally.\n\techo SV_Shortcodes::render_learn( $sv_course->ID );"
new = (
    "if ( $sv_course ) {\n"
    "\t$sv_learn_html = SV_Shortcodes::render_learn( $sv_course->ID );\n"
    "\t// Phase 2B learning interactions (announcements, assignments, Q&A, drip, live, reviews).\n"
    "\tif ( class_exists( 'SV_P2_Player' ) ) {\n"
    "\t\t$sv_learn_html = apply_filters( 'sv_p2_learn_html', $sv_learn_html, $sv_course->ID, get_current_user_id() );\n"
    "\t}\n"
    "\t// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode renderer escapes internally.\n"
    "\techo $sv_learn_html;"
)
assert old in s, 'learn.php anchor not found'
p.write_text(s.replace(old, new, 1))
print('learn.php edited')

t = pathlib.Path('/home/elajremo/public_html/staging/wp-content/themes/skillzversity-theme/single-sv_course.php')
s = t.read_text()
anchor = "\t\t\t<section class=\"course-section\" data-reveal>\n\t\t\t\t<h2><?php esc_html_e( 'Student reviews', 'skillzversity-theme' ); ?></h2>"
assert anchor in s, 'theme anchor not found'
replacement = anchor + (
    "\n\t\t\t\t<?php if ( shortcode_exists( 'sv_course_reviews' ) ) : // Phase 2B reviews (guarded). ?>"
    "\n\t\t\t\t\t<?php echo do_shortcode( '[sv_course_reviews course_id=\"' . $course_id . '\" heading=\"0\"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"
    "\n\t\t\t\t<?php else : ?>"
)
s = s.replace(anchor, replacement, 1)
close_anchor = "\t\t\t\t}\n\t\t\t\t?>\n\t\t\t</section>"
assert close_anchor in s, 'theme close anchor not found'
s = s.replace(close_anchor, "\t\t\t\t}\n\t\t\t\t?>\n\t\t\t\t<?php endif; ?>\n\t\t\t</section>", 1)
t.write_text(s)
print('single-sv_course.php edited')
