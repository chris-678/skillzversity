#!/usr/bin/env python3
"""Add anti-spam guard to enrollment emails:
1) Skip when source is migration/import/bulk (not a genuine new signup).
2) Send the student enrollment email at most once per user+course, ever.
Backup first; abort if anchors not found exactly once.
"""
import pathlib, shutil, sys, time

p = pathlib.Path('/home/elajremo/www.skillzversity.com/wp-content/plugins/skillzversity-lms/includes/phase2/class-sv-p2-notifications.php')
src = p.read_text()

anchor = """\tpublic static function on_enrolled( $user_id, $course_id, $source = '' ) {
\t\t$user   = get_userdata( $user_id );
\t\t$course = get_post( $course_id );
\t\tif ( ! $user || ! $course ) {
\t\t\treturn;
\t\t}
"""
guard = """\tpublic static function on_enrolled( $user_id, $course_id, $source = '' ) {
\t\t// Anti-spam guard (2026-12-16): migration/import enrollments are not
\t\t// new signups — never email students for them.
\t\t$silent_sources = array( 'tutor-migration', 'migration', 'import', 'bulk', 'seed', 'backfill' );
\t\tif ( in_array( sanitize_key( (string) $source ), $silent_sources, true ) ) {
\t\t\treturn;
\t\t}
\t\t// Anti-spam guard: one enrollment email per student per course, ever.
\t\t// Re-enrolls, status refreshes and repeat hook fires stay silent.
\t\t$sent_key = 'sv_enroll_email_sent_' . (int) $course_id;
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
assert src.count(anchor) == 1, f'anchor count {src.count(anchor)}'
backup_dir = pathlib.Path('/home/elajremo/recovery-enrollment-guard-20261216')
backup_dir.mkdir(parents=True, exist_ok=True)
shutil.copy2(p, backup_dir / p.name)
p.write_text(src.replace(anchor, guard))
print('patched ok, backup at', backup_dir / p.name)
