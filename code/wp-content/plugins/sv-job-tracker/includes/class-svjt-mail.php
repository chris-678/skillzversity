<?php
/**
 * Reminder and weekly digest email for the Job Tracker.
 * Opt-in only, low volume, plain text, no asterisks, working
 * unsubscribe in every message. Sends through wp_mail so the site
 * mailer keeps its direct-server primary routing and identity.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVJT_Mail {

    public static function unsubscribe_url(string $token): string {
        return add_query_arg(
            ['action' => 'svjt_unsubscribe', 'token' => $token],
            admin_url('admin-post.php')
        );
    }

    private static function footer(string $token): string {
        $lines = [];
        $lines[] = '';
        $lines[] = 'Open your tracker: ' . home_url('/tools/job-tracker/');
        $lines[] = '';
        $lines[] = 'You get these emails because you turned on Job Tracker reminders in your Skillzversity account.';
        $lines[] = 'Stop these emails any time: ' . self::unsubscribe_url($token);
        $lines[] = 'Skillzversity Career Tools · Learn the skills the future pays for.';
        return implode("\n", $lines) . "\n";
    }

    public static function send(string $to, string $subject, string $body, string $token): bool {
        if (!is_email($to)) {
            return false;
        }
        $subject = str_replace('*', '', $subject);
        $body = str_replace('*', '', $body);
        $headers = [
            'Content-Type: text/plain; charset=UTF-8',
            'List-Unsubscribe: <' . self::unsubscribe_url($token) . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];
        return (bool) wp_mail($to, $subject, $body, $headers);
    }

    /** Deadline within two days, still in Saved. */
    public static function deadline_reminder(string $to, array $job, string $token): bool {
        $title = (string) ($job['title'] ?: 'a job you saved');
        $company = trim((string) ($job['company'] ?? ''));
        $deadline = (string) ($job['deadline'] ?? '');
        $when = $deadline !== '' ? date_i18n('l, F j, Y', strtotime($deadline)) : 'soon';
        $subject = 'Deadline coming up: ' . $title;
        $body = "Hello,\n\n"
            . 'The deadline for ' . $title . ($company !== '' ? ' at ' . $company : '') . ' is ' . $when . ".\n"
            . "It is still in your Saved list, so this is your nudge to tailor your resume and apply in time.\n\n"
            . "Your tailor checklist and cover letter draft are waiting in your tracker. Review them, make them yours, and submit the application yourself on the employer site.\n"
            . self::footer($token);
        return self::send($to, $subject, $body, $token);
    }

    /** Applied seven or more days ago with no stage change. */
    public static function followup_reminder(string $to, array $job, string $token): bool {
        $title = (string) ($job['title'] ?: 'a job you applied for');
        $company = trim((string) ($job['company'] ?? ''));
        $subject = 'Time to follow up: ' . $title;
        $body = "Hello,\n\n"
            . 'You applied for ' . $title . ($company !== '' ? ' at ' . $company : '') . " about a week ago.\n"
            . "A short, polite follow-up can help. Thank them for considering you, restate one strong match from your resume, and ask about next steps.\n\n"
            . "If you hear back, move the job to Interview in your tracker and practise for that exact posting in the Interview Practice Studio.\n"
            . self::footer($token);
        return self::send($to, $subject, $body, $token);
    }

    /** Weekly progress digest for opted-in users. */
    public static function weekly_digest(string $to, array $report, string $token): bool {
        $subject = 'Your job search week in review';
        $lines = [];
        $lines[] = 'Hello,';
        $lines[] = '';
        $lines[] = 'Here is your Job Tracker week in review.';
        $lines[] = '';
        $lines[] = 'Applications sent in the last 7 days: ' . (int) ($report['appliedThisWeek'] ?? 0);
        $lines[] = 'Total applications tracked: ' . (int) ($report['appliedTotal'] ?? 0);
        $rate = $report['responseRate'] ?? null;
        $lines[] = 'Response rate so far: ' . ($rate === null ? 'not enough applications yet to say honestly' : ((int) $rate) . ' percent reached interview or offer');
        $avg = $report['avgMatch'] ?? null;
        $lines[] = 'Average match score: ' . ($avg === null ? 'add a job with your resume to see it' : ((int) $avg) . ' of 100');
        if (!empty($report['nextActions'])) {
            $lines[] = '';
            $lines[] = 'Your next three actions:';
            foreach (array_slice((array) $report['nextActions'], 0, 3) as $i => $action) {
                $lines[] = ($i + 1) . '. ' . (string) $action;
            }
        }
        $body = implode("\n", $lines) . "\n" . self::footer($token);
        return self::send($to, $subject, $body, $token);
    }

    /** User-requested test so they can see exactly what arrives. */
    public static function test_reminder(string $to, string $token): bool {
        $subject = 'Your Job Tracker reminders are on';
        $body = "Hello,\n\n"
            . "This is a test of your Skillzversity Job Tracker reminders.\n"
            . "From now on, we will email you before a saved job deadline and when a follow-up is due, only for jobs in your tracker.\n"
            . self::footer($token);
        return self::send($to, $subject, $body, $token);
    }
}
