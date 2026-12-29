#!/usr/bin/env python3
"""Once-only guards for completion + certificate emails (2026-12-16 anti-spam).
Each student gets each of these at most once per course, ever."""
import pathlib, shutil

p = pathlib.Path('/home/elajremo/www.skillzversity.com/wp-content/plugins/skillzversity-lms/includes/phase2/class-sv-p2-notifications.php')
src = p.read_text()

a1 = """\tpublic static function on_completed( $user_id, $course_id ) {
\t\t$user   = get_userdata( $user_id );
\t\t$course = get_post( $course_id );
\t\tif ( ! $user || ! $course ) {
\t\t\treturn;
\t\t}
"""
g1 = """\tpublic static function on_completed( $user_id, $course_id ) {
\t\t// Anti-spam guard (2026-12-16): one completion email per student per course, ever.
\t\t$sent_key = 'sv_completion_email_sent_' . (int) $course_id;
\t\tif ( get_user_meta( (int) $user_id, $sent_key, true ) ) {
\t\t\treturn;
\t\t}
\t\t$user   = get_userdata( $user_id );
\t\t$course = get_post( $course_id );
\t\tif ( ! $user || ! $course ) {
\t\t\treturn;
\t\t}
\t\tupdate_user_meta( (int) $user_id, $sent_key, current_time( 'mysql' ) );
"""

a2 = """\tpublic static function on_certificate_issued( $user_id, $course_id, $code ) {
\t\t$user   = get_userdata( (int) $user_id );
\t\t$course = get_post( (int) $course_id );
\t\tif ( ! $user ) {
\t\t\treturn;
\t\t}
"""
g2 = """\tpublic static function on_certificate_issued( $user_id, $course_id, $code ) {
\t\t// Anti-spam guard (2026-12-16): one certificate email per student per course, ever.
\t\t$sent_key = 'sv_certificate_email_sent_' . (int) $course_id;
\t\tif ( get_user_meta( (int) $user_id, $sent_key, true ) ) {
\t\t\treturn;
\t\t}
\t\t$user   = get_userdata( (int) $user_id );
\t\t$course = get_post( (int) $course_id );
\t\tif ( ! $user ) {
\t\t\treturn;
\t\t}
\t\tupdate_user_meta( (int) $user_id, $sent_key, current_time( 'mysql' ) );
"""

assert src.count(a1) == 1, f'a1 {src.count(a1)}'
assert src.count(a2) == 1, f'a2 {src.count(a2)}'
backup_dir = pathlib.Path('/home/elajremo/recovery-enrollment-guard-20261216')
backup_dir.mkdir(parents=True, exist_ok=True)
shutil.copy2(p, backup_dir / 'class-sv-p2-notifications-pre-completion-guard.php')
src = src.replace(a1, g1).replace(a2, g2)
p.write_text(src)
print('patched ok')
