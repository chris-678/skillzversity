<?php
/**
 * Live course catalogue for gap → course mapping.
 * Reads title, URL, lesson count and USD price from the live LMS so the
 * gap report never goes stale. Matching: exact normalised tag wins first,
 * else longest tag (3+ chars) contained in the gap term, else null (honest
 * "no course yet" + catalogue link).
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_Catalogue {

    public const CATALOGUE_URL = 'https://skillzversity.com/courses/';

    /** Curated skill tags per course slug (matching vocabulary). */
    private static function tag_map(): array {
        return [
            'data-analysis-with-microsoft-excel' => ['excel', 'microsoft excel', 'pivot tables', 'data cleaning', 'data analysis', 'reporting', 'dashboards', 'kpi reporting', 'spreadsheets', 'vlookup', 'xlookup', 'formulas'],
            'end-to-end-data-analysis-projects-with-microsoft-excel' => ['excel projects', 'data analysis projects', 'portfolio projects'],
            'business-intelligence-with-power-bi' => ['power bi', 'dashboards', 'data visualization', 'business intelligence', 'dax', 'kpi reporting'],
            'power-bi-dax-projects-power-bi-internship' => ['dax', 'power bi dax', 'data modeling'],
            'business-intelligence-with-tableau-desktop' => ['tableau', 'tableau desktop', 'data visualization'],
            'data-analysis-with-python-programming' => ['python', 'pandas', 'data analysis with python'],
            'database-management-with-mysql' => ['sql', 'mysql', 'databases', 'database management'],
            'database-management-internship-with-sql' => ['sql internship', 'sql projects'],
            'financial-analysis-reporting-with-sql' => ['financial analysis', 'financial reporting', 'sql reporting'],
            'financial-analysis-accounting-modeling-with-microsoft-excel' => ['financial modeling', 'accounting', 'financial analysis'],
            'human-resources-analytics-with-microsoft-excel' => ['hr analytics', 'human resources analytics', 'people analytics'],
            'the-project-management-course-beginner-to-project-manager' => ['project management', 'stakeholder management', 'stakeholder communication', 'agile', 'scrum'],
            'power-point-presentation-infographics-mastery' => ['powerpoint', 'power point', 'presentations', 'presentation skills', 'infographics'],
            'graphic-design-with-coreldraw-and-adobe-photoshop' => ['graphic design', 'photoshop', 'coreldraw', 'adobe photoshop'],
        ];
    }

    /** @return array<int,array{title:string,url:string,lessons:int,price:string,tags:string[]}> */
    public static function courses(): array {
        $cached = get_transient('svrb_catalogue_v1');
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }
        $posts = get_posts([
            'post_type' => 'sv_course',
            'post_status' => 'publish',
            'posts_per_page' => 100,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);
        $tagMap = self::tag_map();
        $out = [];
        foreach ($posts as $p) {
            $lessons = 0;
            $cur = json_decode((string) get_post_meta($p->ID, '_sv_curriculum', true), true);
            if (is_array($cur)) {
                foreach ($cur as $mod) {
                    foreach ((array) ($mod['items'] ?? []) as $item) {
                        if (($item['type'] ?? 'lesson') === 'lesson') {
                            $lessons++;
                        }
                    }
                }
            }
            $price = '';
            $productId = (int) get_post_meta($p->ID, '_sv_product_id', true);
            if ($productId && function_exists('wc_get_product')) {
                $product = wc_get_product($productId);
                if ($product) {
                    $raw = $product->get_price();
                    if ($raw === '' || $raw === null) {
                        $price = '';
                    } elseif ((float) $raw <= 0) {
                        $price = 'Free';
                    } else {
                        $price = '$' . number_format((float) $raw, 2);
                    }
                }
            }
            $tags = $tagMap[$p->post_name] ?? [];
            // Always include title-derived tag so new courses can match.
            $tags[] = SVRB_Scoring::normalize($p->post_title);
            $out[] = [
                'id' => $p->ID,
                'title' => html_entity_decode($p->post_title, ENT_QUOTES, 'UTF-8'),
                'url' => get_permalink($p->ID),
                'lessons' => $lessons,
                'price' => $price,
                'tags' => array_values(array_unique($tags)),
            ];
        }
        set_transient('svrb_catalogue_v1', $out, HOUR_IN_SECONDS);
        return $out;
    }

    /** Map one gap term to a course, or null when nothing covers it yet. */
    public static function course_for_gap(string $gapTerm): ?array {
        $gapNorm = SVRB_Scoring::normalize($gapTerm);
        if ($gapNorm === '') {
            return null;
        }
        $courses = self::courses();
        // 1) Exact normalised tag wins.
        foreach ($courses as $c) {
            foreach ($c['tags'] as $tag) {
                if (SVRB_Scoring::normalize($tag) === $gapNorm) {
                    return $c;
                }
            }
        }
        // Generic soft skills have no honest single-course mapping;
        // never attach them to an unrelated course.
        $soft = ['communication','teamwork','attention to detail','problem solving','time management','reliability','organization','organisation','patience','customer service','accuracy','leadership','adaptability','work ethic'];
        if (in_array($gapNorm, $soft, true)) {
            return null;
        }
        // 2) Longest tag (3+ chars) contained in the gap term as whole
        // words (so "sql" inside another word never maps a course).
        $best = null;
        $bestLen = 0;
        $padded = ' ' . $gapNorm . ' ';
        foreach ($courses as $c) {
            foreach ($c['tags'] as $tag) {
                $t = SVRB_Scoring::normalize($tag);
                if (strlen($t) >= 3 && strpos($padded, ' ' . $t . ' ') !== false && strlen($t) > $bestLen) {
                    $best = $c;
                    $bestLen = strlen($t);
                }
            }
        }
        return $best;
    }

    /**
     * Build the grouped gap report: courses grouped so each price shows once,
     * uncovered gaps grouped with an honest no-course card.
     */
    public static function gap_report(array $gaps): array {
        $byCourse = [];
        $uncovered = [];
        foreach ($gaps as $g) {
            $course = self::course_for_gap((string) $g['term']);
            if ($course === null) {
                $uncovered[] = $g;
                continue;
            }
            $key = (string) $course['id'];
            if (!isset($byCourse[$key])) {
                $byCourse[$key] = ['course' => $course, 'skills' => []];
            }
            $byCourse[$key]['skills'][] = $g;
        }
        return [
            'groups' => array_values($byCourse),
            'uncovered' => $uncovered,
            'catalogueUrl' => self::CATALOGUE_URL,
        ];
    }
}
