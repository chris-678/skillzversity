<?php
/**
 * Plugin Name: SV Eden Dashboard Card
 * Description: Eden mentor card on the student dashboard. Pilot/admin gated
 * until Chris verdict; students at large do not see Eden yet.
 * Feature flag: /home/elajremo/eden/config.json (enabled, pilot_only).
 * Rollback: delete this file or set enabled false in the config.
 */
if (!defined('ABSPATH')) exit;

add_filter('sv_dashboard_sections', function ($sections, $user_id) {
    $cfgfile = '/home/elajremo/eden/config.json';
    $cfg = file_exists($cfgfile) ? (json_decode(file_get_contents($cfgfile), true) ?: []) : [];
    if (!($cfg['enabled'] ?? true)) return $sections;
    $is_admin = current_user_can('manage_options');
    $is_pilot = get_user_meta($user_id, 'sv_eden_pilot', true) === '1';
    if (($cfg['pilot_only'] ?? true) && !$is_admin && !$is_pilot) return $sections;

    global $wpdb;
    $user = get_userdata($user_id);
    $name = $user ? ($user->first_name ?: $user->display_name) : 'there';

    // Real next step from real progress: first enrolled course, lessons done.
    $next_step = 'Tell me a skill you claim or a goal you want, and I will build your plan with you from exactly where you are.';
    $opening = 'I am Eden, your mentor. I respect skills you claim from another platform, work, or self-study, and I walk with you from learning to resume, portfolio, job search and interview prep. No course completion is required before career help.';
    // Claimed skills are respected immediately and labelled self-reported.
    $claimed_names = [];
    $mem_table = $wpdb->prefix . 'sv_eden_memory';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $mem_table)) === $mem_table) {
        $claimed_body = $wpdb->get_var($wpdb->prepare(
            "SELECT body FROM {$mem_table} WHERE user_id=%d AND kind='claimed_skills'", $user_id));
        $claimed_rows = $claimed_body ? json_decode($claimed_body, true) : [];
        foreach (is_array($claimed_rows) ? $claimed_rows : [] as $c) {
            if (!empty($c['skill'])) $claimed_names[] = $c['skill'];
        }
    }
    if ($claimed_names) {
        $opening = 'I respect your claimed ' . implode(', ', $claimed_names) .
            ', wherever you learned it. I will build on that stage now for your resume, portfolio, job search, interview prep, LinkedIn, or a course that fills a real gap.';
        $next_step = 'Use your claimed ' . implode(', ', $claimed_names) .
            ' with Eden now: build a resume or portfolio, search jobs, practise interviews, or choose a course for the next gap. No restart from zero.';
    }
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT e.course_id, c.post_title FROM {$wpdb->prefix}sv_enrollments e
         JOIN {$wpdb->posts} c ON c.ID = e.course_id
         WHERE e.user_id = %d ORDER BY e.id ASC LIMIT 1", $user_id), ARRAY_A);
    if ($row) {
        $cid = (int) $row['course_id'];
        $done = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}sv_progress WHERE user_id=%d AND course_id=%d AND item_type='lesson' AND status='completed'",
            $user_id, $cid));
        $lessons = $wpdb->get_results($wpdb->prepare(
            "SELECT p.post_title FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' AND pm.meta_value=%d
             WHERE p.post_type='sv_lesson' AND p.post_status='publish' ORDER BY p.menu_order, p.ID", $cid), ARRAY_A);
        $total = count($lessons ?: []);
        $course = html_entity_decode($row['post_title'], ENT_QUOTES);
        if (isset($lessons[$done])) {
            $next = html_entity_decode($lessons[$done]['post_title'], ENT_QUOTES);
            $next_step = 'Today: ' . $next . ' in ' . $course . ' (' . $done . ' of ' . $total . ' lessons done). About 10 focused minutes.';
            $opening = $done > 0
                ? 'Good to see you back. You have finished ' . $done . ' of ' . $total . ' lessons in ' . $course . ', that is real momentum. Shall we take the next one together?'
                : ($claimed_names
                    ? 'Welcome in. You bring claimed ' . implode(', ', $claimed_names) . ' with you, and I respect that stage. We can use ' . $course . ' to fill real gaps, or go straight to resume, portfolio, job search, interview, or LinkedIn with Eden.'
                    : 'Welcome in. Your ' . $course . ' journey is ready when you are, and I will guide you lesson by lesson, then into your career.');
        } else {
            $next_step = 'You finished the lessons in ' . $course . '. Next we turn that into proof: resume, portfolio and interview practice, together.';
            $opening = 'Look at that, ' . $course . ' lessons complete. Now let us make employers see it.';
        }
    }

    $eden = home_url('/eden/');
    $career = [
        'resume' => 'Resume with Eden', 'portfolio' => 'Portfolio with Eden',
        'jobs' => 'Job search with Eden', 'interview' => 'Interview with Eden',
        'linkedin' => 'LinkedIn with Eden',
    ];
    ob_start();
    ?>
    <section id="sv-eden-card" aria-labelledby="sv-eden-card-h" style="margin:18px 0;border-radius:20px;padding:22px;color:#fff;background:linear-gradient(135deg,#0A1F44,#0B3DFF 72%,#FF7A00 150%);box-shadow:0 14px 34px rgba(10,31,68,.28)">
      <div style="display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap">
        <div aria-hidden="true" style="flex:none;width:52px;height:52px;border-radius:50%;background:rgba(255,255,255,.18);display:grid;place-items:center;font-size:26px">🌱</div>
        <div style="flex:1;min-width:220px">
          <p style="margin:0;font-size:12px;text-transform:uppercase;letter-spacing:.07em;opacity:.85">Your AI mentor<?php echo $is_admin ? ' · Admin preview' : ''; ?></p>
          <h2 id="sv-eden-card-h" style="margin:4px 0 6px;font-size:24px;color:#fff">Eden, with you, <?php echo esc_html($name); ?></h2>
          <p style="margin:0;line-height:1.55;opacity:.96"><?php echo esc_html($opening); ?></p>
          <p style="margin:12px 0 0;background:rgba(255,255,255,.14);border-radius:12px;padding:10px 14px;line-height:1.5"><strong>Your next step:</strong> <?php echo esc_html($next_step); ?></p>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px">
            <a href="<?php echo esc_url($eden); ?>" style="background:#FF7A00;color:#fff;font-weight:700;padding:11px 18px;border-radius:999px;text-decoration:none">Talk to Eden</a>
            <a href="<?php echo esc_url($eden . '#chatH'); ?>" style="background:rgba(255,255,255,.16);color:#fff;font-weight:600;padding:11px 18px;border-radius:999px;text-decoration:none">Voice with Eden</a>
            <?php foreach ($career as $k => $label): ?>
            <a href="<?php echo esc_url($eden . '?tool=' . $k . '&start=' . $k . '#career'); ?>" style="background:rgba(255,255,255,.16);color:#fff;font-weight:600;padding:11px 15px;border-radius:999px;text-decoration:none"><?php echo esc_html($label); ?></a>
            <?php endforeach; ?>
          </div>
          <p style="margin:12px 0 0;font-size:13px;opacity:.88">Eden meets you where you are and builds with you right here, she never sends you away to do it alone. Nothing is published, sent or submitted without your tap.</p>
        </div>
      </div>
    </section>
    <script>
    (function(){var card=document.getElementById('sv-eden-card');var anchor=document.getElementById('my-courses');
    if(card&&anchor&&anchor.parentNode){anchor.parentNode.insertBefore(card,anchor);}})();
    </script>
    <?php
    // Prepend inside the sections chain; the script lifts the card above
    // My courses so Eden greets the student near the top of the dashboard.
    return ob_get_clean() . $sections;
}, 5, 2);
