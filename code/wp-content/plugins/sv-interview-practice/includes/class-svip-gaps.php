<?php
/**
 * Gap topic to real Skillzversity course/lesson mapping.
 * Only published courses and lessons are linked, resolved live from the
 * LMS so a link can never point at an invented or removed course.
 * When nothing covers a topic yet, the honest answer is the catalogue.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVIP_Gaps {

    public const CATALOGUE_URL = 'https://skillzversity.com/courses/';

    /** Topic keywords to course slug, most specific first. */
    private static function map(): array {
        return [
            'dax' => 'business-intelligence-with-power-bi',
            'power bi' => 'business-intelligence-with-power-bi',
            'power query' => 'data-analysis-with-microsoft-excel',
            'pivot' => 'data-analysis-with-microsoft-excel',
            'xlookup' => 'data-analysis-with-microsoft-excel',
            'vlookup' => 'data-analysis-with-microsoft-excel',
            'formula' => 'data-analysis-with-microsoft-excel',
            'excel' => 'data-analysis-with-microsoft-excel',
            'spreadsheet' => 'data-analysis-with-microsoft-excel',
            'sql' => 'database-management-with-mysql',
            'mysql' => 'database-management-with-mysql',
            'join' => 'database-management-with-mysql',
            'database' => 'database-management-with-mysql',
            'python' => 'data-analysis-with-python-programming',
            'pandas' => 'data-analysis-with-python-programming',
            'tableau' => 'business-intelligence-with-tableau-desktop',
            'data modeling' => 'business-intelligence-with-power-bi',
            'data modelling' => 'business-intelligence-with-power-bi',
            'dashboard' => 'business-intelligence-with-power-bi',
            'data visualization' => 'business-intelligence-with-power-bi',
            'data visualisation' => 'business-intelligence-with-power-bi',
            'data cleaning' => 'data-analysis-with-microsoft-excel',
            'kpi reporting' => 'data-analysis-with-microsoft-excel',
            'kpi design' => 'data-analysis-with-microsoft-excel',
            'reporting' => 'data-analysis-with-microsoft-excel',
            'data analysis' => 'data-analysis-with-microsoft-excel',
            'financial' => 'financial-analysis-reporting-with-sql',
            'presentation' => 'power-point-presentation-infographics-mastery',
            'powerpoint' => 'power-point-presentation-infographics-mastery',
            'project management' => 'the-project-management-course-beginner-to-project-manager',
            'project planning' => 'the-project-management-course-beginner-to-project-manager',
            'agile' => 'the-project-management-course-beginner-to-project-manager',
            'scrum' => 'the-project-management-course-beginner-to-project-manager',
            'stakeholder' => 'the-project-management-course-beginner-to-project-manager',
            'graphic design' => 'graphic-design-with-coreldraw-and-adobe-photoshop',
            'visual design' => 'graphic-design-with-coreldraw-and-adobe-photoshop',
            'brand design' => 'graphic-design-with-coreldraw-and-adobe-photoshop',
            'photoshop' => 'graphic-design-with-coreldraw-and-adobe-photoshop',
            'coreldraw' => 'graphic-design-with-coreldraw-and-adobe-photoshop',
            'financial modeling' => 'financial-analysis-accounting-amp-modeling-with-microsoft-excel',
            'financial modelling' => 'financial-analysis-accounting-amp-modeling-with-microsoft-excel',
            'accounting' => 'financial-analysis-accounting-amp-modeling-with-microsoft-excel',
            'hr analytics' => 'human-resources-analytics-with-microsoft-excel',
            'human resources analytics' => 'human-resources-analytics-with-microsoft-excel',
        ];
    }

    /**
     * Resolve a gap topic to a live course, and the best-matching lesson
     * inside it by title. Returns null when no real course covers it.
     * @return array{courseTitle:string,courseUrl:string,lessonTitle:string,lessonUrl:string}|null
     */
    public static function resolve(string $topic): ?array {
        $topicNorm = strtolower(trim($topic));
        if ($topicNorm === '') {
            return null;
        }
        $slug = null;
        $matchedKey = '';
        foreach (self::map() as $key => $courseSlug) {
            if (str_contains($topicNorm, $key) && strlen($key) > strlen($matchedKey)) {
                $slug = $courseSlug;
                $matchedKey = $key;
            }
        }
        if ($slug === null) {
            return null;
        }
        $cacheKey = 'svip_gap_' . md5($slug . '|' . $topicNorm);
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached['found'] ? $cached['data'] : null;
        }
        $courses = get_posts([
            'post_type' => 'sv_course',
            'post_status' => 'publish',
            'name' => $slug,
            'posts_per_page' => 1,
        ]);
        if (empty($courses)) {
            set_transient($cacheKey, ['found' => false, 'data' => null], HOUR_IN_SECONDS);
            return null;
        }
        $course = $courses[0];
        $result = [
            'courseTitle' => html_entity_decode($course->post_title, ENT_QUOTES, 'UTF-8'),
            'courseUrl' => (string) get_permalink($course->ID),
            'lessonTitle' => '',
            'lessonUrl' => '',
        ];
        // Best lesson: most topic words present in the lesson title.
        $words = array_filter(preg_split('/[^a-z0-9]+/', $topicNorm) ?: [], static fn($w) => strlen($w) >= 3);
        if (!empty($words)) {
            $lessons = get_posts([
                'post_type' => 'sv_lesson',
                'post_status' => 'publish',
                'posts_per_page' => 200,
                'meta_key' => '_sv_course_id',
                'meta_value' => $course->ID,
                'fields' => 'ids',
            ]);
            $bestId = 0;
            $bestScore = 0;
            $bestSpecific = false;
            $generic = ['sql' => 1, 'excel' => 1, 'data' => 1, 'power' => 1, 'mysql' => 1];
            foreach ($lessons as $lessonId) {
                $title = strtolower((string) get_the_title($lessonId));
                $score = 0;
                $specific = false;
                foreach ($words as $w) {
                    $stem = rtrim($w, 's');
                    if (str_contains($title, $w) || ($stem !== $w && str_contains($title, $stem))) {
                        // Specific words outweigh generic ones, so
                        // "sql joins" lands on a joins lesson, not the
                        // first lesson with MySQL in its title.
                        $score += $generic[$w] ?? strlen($w);
                        if (!isset($generic[$w]) && strlen($w) >= 4) {
                            $specific = true;
                        }
                    }
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestId = (int) $lessonId;
                    $bestSpecific = $specific;
                }
            }
            if ($bestId > 0 && $bestScore > 0 && $bestSpecific) {
                $result['lessonTitle'] = html_entity_decode((string) get_the_title($bestId), ENT_QUOTES, 'UTF-8');
                $result['lessonUrl'] = (string) get_permalink($bestId);
            }
        }
        set_transient($cacheKey, ['found' => true, 'data' => $result], HOUR_IN_SECONDS);
        return $result;
    }
}
