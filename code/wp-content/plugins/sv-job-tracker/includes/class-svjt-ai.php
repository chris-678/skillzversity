<?php
/**
 * AI analysis for the Job Match and Application Tracker, via the site
 * existing SV_AI provider. One call per added job: extract the posting
 * facts, list requirements, build a tailor checklist and draft a cover
 * letter from the user real history only. The match score itself is
 * computed deterministically from the requirements, never by the model,
 * so it stays explainable: matched terms and missing terms are shown.
 * Honesty: nothing invented. Missing detail becomes a square-bracket
 * placeholder the user fills with their own true detail.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVJT_AI {

    private static function parse_json(string $text): ?array {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*/i', '', $t);
        $t = preg_replace('/\s*```$/', '', (string) $t);
        $start = strpos((string) $t, '{');
        $end = strrpos((string) $t, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $data = json_decode(substr((string) $t, $start, $end - $start + 1), true);
        return is_array($data) ? $data : null;
    }

    /** Plain text only: strip markdown markers the model may add. */
    public static function clean(string $s, int $max = 1200): string {
        $s = str_replace(['*', '#', '`'], '', $s);
        $s = trim((string) preg_replace('/[ \t]+/', ' ', $s));
        return mb_substr($s, 0, $max);
    }

    private static function clean_multiline(string $s, int $max = 6000): string {
        $s = str_replace(['*', '#', '`'], '', $s);
        $s = trim((string) preg_replace("/\n{3,}/", "\n\n", $s));
        return mb_substr($s, 0, $max);
    }

    private static function clean_list($v, int $maxItems = 6, int $maxLen = 300): array {
        $out = [];
        foreach ((array) ($v ?? []) as $item) {
            $s = self::clean((string) $item, $maxLen);
            if ($s !== '') {
                $out[] = $s;
            }
            if (count($out) >= $maxItems) {
                break;
            }
        }
        return $out;
    }

    /**
     * Remove numbers in the cover letter that the resume does not
     * support. A drafted metric the user never stated must never ship.
     */
    private static function guard_letter_numbers(string $letter, string $resume): string {
        $supported = [];
        if (preg_match_all('/\d[\d,.]*/', $resume, $m)) {
            foreach ($m[0] as $n) {
                $supported[rtrim($n, '.,')] = true;
            }
        }
        return (string) preg_replace_callback('/\d[\d,.]*/', static function (array $m) use ($supported): string {
            $n = rtrim($m[0], '.,');
            // Small counts and years the letter structure needs are fine
            // only when supported too; everything else is a placeholder.
            return isset($supported[$n]) ? $m[0] : '[add your true number]';
        }, $letter);
    }

    /**
     * Analyse one posting against the user resume.
     * @return array|WP_Error {title, company, location, deadline,
     *   requirements[{term,importance}], checklist[], coverLetter, gapTopics[]}
     */
    public static function analyse(string $posting, string $resume, string $targetRole = '') {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return new WP_Error('svjt_ai_unavailable', 'Matching is temporarily unavailable. Your job text is still on this screen. Please try again in a moment.');
        }
        $hasResume = mb_strlen(trim($resume)) >= 80;
        $system = 'You are a careful career assistant at Skillzversity. You read a job posting and a candidate resume. You never invent experience, employers, skills, dates or numbers for the candidate. Where the resume is silent, you use a square-bracket placeholder like [your example] or [add your true number]. Output ONLY a single valid JSON object, no markdown, no asterisks, plain language a beginner can follow.';
        $resumeBlock = $hasResume ? $resume : '(The candidate has not added a resume yet. Write the checklist and cover letter with placeholders for their own true detail.)';
        $roleLine = $targetRole !== '' ? "CANDIDATE TARGET ROLE: {$targetRole}\n" : '';
        $prompt = <<<PROMPT
Read this job posting and candidate resume. Extract the posting facts and prepare the candidate to apply honestly.

{$roleLine}JOB POSTING:
{$posting}

CANDIDATE RESUME:
{$resumeBlock}

Return JSON with EXACTLY this shape:
{
  "title": "job title from the posting, or empty string",
  "company": "company name from the posting, or empty string",
  "location": "location or remote wording exactly as the posting states, or empty string",
  "deadline": "application deadline as YYYY-MM-DD if the posting states one, else empty string",
  "requirements": [{"term": "skill or requirement, 1 to 4 words", "importance": "must or nice"}],
  "checklist": ["one short tailor step the candidate can do before applying"],
  "coverLetter": "a ready to edit cover letter, 200 to 300 words, plain paragraphs separated by blank lines",
  "gapTopics": ["skill topic to learn next, 1 to 3 words"]
}

HARD RULES:
- requirements: 6 to 14 items, only skills and requirements the posting actually asks for. Mark the core ones must, the rest nice. Short terms an ATS would scan for, for example pivot tables, sql joins, customer service.
- checklist: 4 to 6 steps. Name keywords the resume already supports that should move near the top, and gaps the candidate must close or address honestly. Never tell the candidate to claim a skill they do not have.
- coverLetter: use ONLY facts from the resume. Never invent employers, tools, years or numbers. Use placeholders in square brackets where the candidate must add their own true detail. Address it to the hiring team if no name is given. End with a polite close and a placeholder for their name if the resume does not state it.
- gapTopics: up to 3 topics from the requirements the resume does not yet prove. Empty list if the resume proves them all.
- deadline: only if the posting states a real date. Never guess a deadline.
PROMPT;
        $data = null;
        for ($attempt = 0; $attempt < 2 && $data === null; $attempt++) {
            $raw = SV_AI::complete($prompt, $system);
            if (is_wp_error($raw)) {
                return new WP_Error('svjt_ai_failed', 'Matching could not finish just now. Your job text is still on this screen. Please press add again.');
            }
            $data = self::parse_json((string) $raw);
            if ($data !== null && empty($data['requirements'])) {
                $data = null;
            }
        }
        if ($data === null) {
            return new WP_Error('svjt_ai_parse', 'Matching returned an unreadable result. Your job text is still on this screen. Please press add again.');
        }
        $requirements = [];
        $seen = [];
        foreach ((array) $data['requirements'] as $r) {
            if (!is_array($r)) {
                continue;
            }
            $term = self::clean((string) ($r['term'] ?? ''), 60);
            $key = strtolower($term);
            if ($term === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $requirements[] = [
                'term' => $term,
                'importance' => (($r['importance'] ?? '') === 'must') ? 'must' : 'nice',
            ];
            if (count($requirements) >= 14) {
                break;
            }
        }
        if (empty($requirements)) {
            return new WP_Error('svjt_ai_parse', 'We could not read clear requirements from that posting. Paste the full posting text and try again.');
        }
        $deadline = self::clean((string) ($data['deadline'] ?? ''), 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline) || strtotime($deadline) === false) {
            $deadline = '';
        }
        $letter = self::clean_multiline((string) ($data['coverLetter'] ?? ''), 6000);
        if ($hasResume && $letter !== '') {
            $letter = self::guard_letter_numbers($letter, $resume);
        }
        return [
            'title' => self::clean((string) ($data['title'] ?? ''), 160),
            'company' => self::clean((string) ($data['company'] ?? ''), 160),
            'location' => self::clean((string) ($data['location'] ?? ''), 160),
            'deadline' => $deadline,
            'requirements' => $requirements,
            'checklist' => self::clean_list($data['checklist'] ?? [], 6, 320),
            'coverLetter' => $letter,
            'gapTopics' => self::clean_list($data['gapTopics'] ?? [], 3, 60),
        ];
    }

    /**
     * Deterministic, explainable match: weighted share of posting
     * requirements the resume text proves. Reuses the Resume Builder
     * scoring engine when present so both tools agree.
     * @return array{score:?int, matched:array, missing:array}
     */
    public static function match(string $resume, array $requirements): array {
        if (mb_strlen(trim($resume)) < 80 || empty($requirements)) {
            return ['score' => null, 'matched' => [], 'missing' => array_values($requirements)];
        }
        if (class_exists('SVRB_Scoring')) {
            $res = SVRB_Scoring::score($resume, $requirements);
            return [
                'score' => $res['score'],
                'matched' => array_values((array) $res['matched']),
                'missing' => array_values((array) $res['missing']),
            ];
        }
        $hay = strtolower($resume);
        $matched = [];
        $missing = [];
        $totalW = 0;
        $matchedW = 0;
        foreach ($requirements as $r) {
            $w = ($r['importance'] === 'must') ? 2 : 1;
            $totalW += $w;
            if (str_contains($hay, strtolower((string) $r['term']))) {
                $matchedW += $w;
                $matched[] = $r;
            } else {
                $missing[] = $r;
            }
        }
        return [
            'score' => $totalW > 0 ? (int) round(100 * $matchedW / $totalW) : null,
            'matched' => $matched,
            'missing' => $missing,
        ];
    }
}
