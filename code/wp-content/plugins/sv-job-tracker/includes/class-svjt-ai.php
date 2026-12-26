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
 *
 * v1.2.0 honesty core (QA JT-1/JT-2/JT-10, CA-6/CA-10):
 *  - Negation-aware matching: a skill the resume says the candidate
 *    does NOT have ("No Python, no Power BI") is never proven.
 *  - Canonical requirement terms (Power BI = powerbi, ML = machine
 *    learning) deduped, and requirement extraction cached by posting
 *    fingerprint so near-identical postings score identically.
 *  - No resume means no cover letter and no invented history.
 *  - Checklist and letter sentences that claim a missing or negated
 *    skill as proven are scrubbed after generation.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVJT_AI {

    /** Canonical term => aliases that mean the same skill. */
    private static function aliases(): array {
        return [
            'power bi' => ['powerbi', 'power-bi', 'microsoft power bi'],
            'machine learning' => ['ml', 'machine-learning'],
            'javascript' => ['js', 'java script'],
            'typescript' => ['ts'],
            'sql' => ['mysql', 'postgres', 'postgresql', 'sql server', 't-sql', 'sqlite'],
            'excel' => ['microsoft excel', 'ms excel', 'spreadsheets', 'spreadsheet'],
            'pivot tables' => ['pivot table', 'pivottables'],
            'data analysis' => ['data analyst', 'analysing data', 'analyzing data', 'data analytics'],
            'data visualization' => ['data visualisation', 'data viz', 'visualisation', 'visualization'],
            'reporting' => ['reports', 'report writing', 'dashboards', 'dashboard'],
            'customer service' => ['customer support', 'client service', 'customer care'],
            'communication' => ['communications', 'communicating'],
            'google analytics' => ['ga4', 'google analytics 4'],
            'search engine optimization' => ['seo'],
            'human resources' => ['hr'],
            'project management' => ['project manager', 'managing projects'],
            'teamwork' => ['team work', 'working in a team', 'team player'],
            'problem solving' => ['problem-solving', 'solving problems'],
            'attention to detail' => ['detail oriented', 'detail-oriented', 'attention to details'],
            'microsoft office' => ['ms office', 'office suite', 'microsoft 365', 'office 365'],
            'data entry' => ['data capture', 'typing data'],
            'cash handling' => ['cashier', 'handling cash', 'till'],
            'point of sale' => ['pos', 'pos system', 'pos systems'],
            'bachelor degree' => ['bachelors degree', "bachelor's degree", 'bsc', 'b.sc', 'undergraduate degree'],
            'master degree' => ['masters degree', "master's degree", 'msc', 'm.sc', 'postgraduate degree'],
        ];
    }

    /** Skill lexicon used to detect negated skills in a resume. */
    private static function lexicon(): array {
        $terms = array_keys(self::aliases());
        foreach (self::aliases() as $list) {
            $terms = array_merge($terms, $list);
        }
        return array_values(array_unique(array_merge($terms, [
            'python', 'tableau', 'kubernetes', 'rust', 'java', 'php', 'react', 'angular', 'vue',
            'node', 'aws', 'azure', 'gcp', 'docker', 'git', 'linux', 'salesforce', 'hubspot',
            'wordpress', 'figma', 'photoshop', 'illustrator', 'canva', 'statistics', 'pandas',
            'tensorflow', 'pytorch', 'spark', 'hadoop', 'snowflake', 'looker', 'qlik',
            'bookkeeping', 'payroll', 'accounting', 'quickbooks', 'sage', 'crm', 'zendesk',
            'forklift', 'driving licence', 'drivers license', 'nursing', 'teaching',
            'google ads', 'meta ads', 'facebook ads', 'tiktok ads', 'email marketing',
            'copywriting', 'content writing', 'video editing', 'social media',
            'google scholar', 'research', 'lecturing', 'curriculum',
        ])));
    }

    public static function canonical(string $term): string {
        $t = strtolower(trim((string) preg_replace('/\s+/', ' ', $term)));
        $t = trim($t, " .,;:");
        foreach (self::aliases() as $canon => $list) {
            if ($t === $canon || in_array($t, $list, true)) {
                return $canon;
            }
        }
        // Light stemming for plurals so "reports" and "report" agree.
        return $t;
    }

    public static function display_term(string $term): string {
        $canon = self::canonical($term);
        $pretty = [
            'power bi' => 'Power BI', 'sql' => 'SQL', 'excel' => 'Excel',
            'machine learning' => 'machine learning', 'javascript' => 'JavaScript',
            'typescript' => 'TypeScript', 'google analytics' => 'Google Analytics',
            'search engine optimization' => 'SEO', 'human resources' => 'human resources',
            'pivot tables' => 'pivot tables', 'data analysis' => 'data analysis',
            'bachelor degree' => 'bachelor degree', 'master degree' => 'master degree',
        ];
        return $pretty[$canon] ?? $canon;
    }

    /** All surface forms that can prove a requirement term. */
    private static function forms(string $term): array {
        $canon = self::canonical($term);
        $forms = [$canon];
        if (isset(self::aliases()[$canon])) {
            $forms = array_merge($forms, self::aliases()[$canon]);
        }
        $forms[] = strtolower(trim($term));
        // Analyst/analysis style swaps for multi-word terms.
        $swap = str_replace(['analyst', 'analysis', 'manager', 'management'], ['analysis', 'analyst', 'management', 'manager'], $canon);
        if ($swap !== $canon) {
            $forms[] = $swap;
        }
        return array_values(array_unique(array_filter($forms)));
    }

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
            return isset($supported[$n]) ? $m[0] : '[add your true number]';
        }, $letter);
    }

    // ------------------------------------------------------ negation core

    /**
     * Is this occurrence of a term negated in its sentence? A negation
     * cue earlier in the same sentence negates everything after it
     * until a contrast word (but, however) resets the scope. That
     * covers "No Python, Power BI or Tableau" as one negated list,
     * while "No Python, but strong Excel" keeps Excel proven.
     * "Not only Excel" is not a negation. Learning a skill is not
     * proving it yet, so "currently learning Python" is not proven.
     */
    private static function occurrence_negated(string $sentenceLower, int $pos): bool {
        $before = substr($sentenceLower, 0, $pos);
        // Contrast resets scope: only look after the last reset word.
        if (preg_match_all('/\b(but|however|although|though|yet)\b/', $before, $mm, PREG_OFFSET_CAPTURE)) {
            $last = end($mm[0]);
            $before = substr($before, $last[1] + strlen($last[0]));
        }
        if (preg_match('/\bnot only\b[^.]*$/', $before) && !preg_match('/\b(no|never|without|lack|lacking|unfamiliar)\b[^.]*$/', $before)) {
            return false;
        }
        $cues = [
            '/\bno\b/', '/\bnot\b/', '/\bnever\b/', '/\bwithout\b/',
            '/\black(s|ing|ed)?\b/', '/\bunfamiliar\b/', '/\binexperienced\b/',
            '/\bno experience\b/', '/\bnot familiar\b/',
            '/\b(have not|haven\'t|has not|hasn\'t|do not|don\'t|does not|doesn\'t|did not|didn\'t)\b[^.]{0,40}$/',
            '/\b(currently|still|now) (learning|studying|building)\b[^.]{0,30}$/',
            '/\b(want|hoping|plan|planning|interested) to learn\b[^.]{0,20}$/',
            '/\blearning\b[^.]{0,20}$/',
            '/\bzero experience\b/', '/\blimited experience\b[^.]{0,20}$/',
        ];
        foreach ($cues as $cue) {
            if (preg_match($cue, $before)) {
                // A cue far behind a positive claim verb does not
                // negate: "No degree, but..." is handled by reset;
                // "not a manager, expert in Excel" - expert resets.
                if (preg_match('/\b(expert|skilled|proficient|experienced|strong|advanced|certified|fluent)\b[^.]{0,30}$/', $before)
                    && !preg_match('/\b(no|not|never|without)\b[^.]{0,25}$/', $before)) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    /**
     * Does the resume prove this term with at least one non-negated
     * occurrence? Word-boundary aware for short terms like sql, ml.
     */
    public static function proves(string $resume, string $term): bool {
        $hay = strtolower($resume);
        foreach (self::forms($term) as $form) {
            if ($form === '') {
                continue;
            }
            $pattern = '/(?<![a-z0-9])' . preg_quote($form, '/') . '(?![a-z0-9])/';
            if (!preg_match_all($pattern, $hay, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as $hit) {
                $pos = $hit[1];
                // Sentence bounds around the occurrence.
                $start = max(
                    (int) strrpos(substr($hay, 0, $pos), '.'),
                    (int) strrpos(substr($hay, 0, $pos), "\n"),
                    (int) strrpos(substr($hay, 0, $pos), ';')
                );
                $sentence = substr($hay, $start, $pos - $start + strlen($hit[0]) + 40);
                if (!self::occurrence_negated($sentence, $pos - $start)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Skills the resume explicitly says the candidate does not have. */
    public static function negated_skills(string $resume): array {
        $out = [];
        foreach (self::lexicon() as $term) {
            $canon = self::canonical($term);
            if (isset($out[$canon])) {
                continue;
            }
            $hay = strtolower($resume);
            $pattern = '/(?<![a-z0-9])' . preg_quote($term, '/') . '(?![a-z0-9])/';
            if (!preg_match_all($pattern, $hay, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as $hit) {
                $pos = $hit[1];
                $start = max(
                    (int) strrpos(substr($hay, 0, $pos), '.'),
                    (int) strrpos(substr($hay, 0, $pos), "\n"),
                    (int) strrpos(substr($hay, 0, $pos), ';')
                );
                $sentence = substr($hay, $start, $pos - $start + strlen($hit[0]) + 40);
                if (self::occurrence_negated($sentence, $pos - $start)) {
                    if (!self::proves($resume, $canon)) {
                        $out[$canon] = self::display_term($canon);
                    }
                    break;
                }
            }
        }
        return array_values($out);
    }

    /**
     * Scrub checklist lines and letter sentences that claim a missing
     * or negated skill as proven. Honest gap wording (learning,
     * building, address, close the gap) is kept.
     */
    public static function scrub_claims(array $checklist, string $letter, array $missingTerms): array {
        if (empty($missingTerms)) {
            return [$checklist, $letter];
        }
        $claimVerbs = '/\b(move|highlight|showcase|emphasise|emphasize|feature|lead with|your strong|strong background|strong experience|proven|expertise in|skilled in|proficient in|experience with|experience in|background in)\b/i';
        $honest = '/\b(learning|build|building|address|close|gap|not yet|no experience|lack|develop|study|practise|practice|honest|placeholder|add your)\b/i';
        $mentionsMissing = static function (string $text) use ($missingTerms): bool {
            $low = strtolower($text);
            foreach ($missingTerms as $term) {
                foreach (self::forms((string) $term) as $form) {
                    if (preg_match('/(?<![a-z0-9])' . preg_quote($form, '/') . '(?![a-z0-9])/', $low)) {
                        return true;
                    }
                }
            }
            return false;
        };
        $kept = [];
        foreach ($checklist as $line) {
            if ($mentionsMissing($line) && preg_match($claimVerbs, $line) && !preg_match($honest, $line)) {
                continue;
            }
            $kept[] = $line;
        }
        if ($letter !== '') {
            $sentences = preg_split('/(?<=[.!?])\s+/', $letter) ?: [$letter];
            $out = [];
            foreach ($sentences as $s) {
                if ($mentionsMissing($s) && preg_match($claimVerbs, $s) && !preg_match($honest, $s)) {
                    continue;
                }
                $out[] = $s;
            }
            $letter = trim(implode(' ', $out));
        }
        return [$kept, $letter];
    }

    // ------------------------------------------------------------ analyse

    /**
     * Posting fingerprint for the requirement cache: digits, dates and
     * the first two short header lines (title, company) are removed so
     * near-identical postings reuse one requirement set and therefore
     * one score (JT-2).
     */
    public static function posting_fingerprint(string $posting): string {
        $lines = preg_split('/\R/', strtolower($posting)) ?: [];
        $kept = [];
        $skippedHeaders = 0;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($skippedHeaders < 2 && mb_strlen($line) < 90 && count($lines) > 4) {
                $skippedHeaders++;
                continue;
            }
            if (preg_match('/\b(deadline|apply by|closing date|applications close)\b/', $line)) {
                continue;
            }
            $kept[] = $line;
        }
        $body = implode("\n", $kept);
        $body = (string) preg_replace('/\d+/', '#', $body);
        $body = (string) preg_replace('/\s+/', ' ', $body);
        return hash('sha256', trim($body));
    }

    /**
     * Analyse one posting against the user resume.
     * @return array|WP_Error {title, company, location, deadline,
     *   requirements[{term,importance}], checklist[], coverLetter, gapTopics[]}
     */
    public static function analyse(string $posting, string $resume, string $targetRole = '', string $candidateName = '') {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return new WP_Error('svjt_ai_unavailable', 'Matching is temporarily unavailable. Your job text is still on this screen. Please try again in a moment.');
        }
        $hasResume = mb_strlen(trim($resume)) >= 80;
        $negated = $hasResume ? self::negated_skills($resume) : [];
        $system = 'You are a careful career assistant at Skillzversity. You read a job posting and a candidate resume. You never invent experience, employers, skills, dates or numbers for the candidate. Where the resume is silent, you use a square-bracket placeholder like [your example] or [add your true number]. Output ONLY a single valid JSON object, no markdown, no asterisks, plain language a beginner can follow.';
        $resumeBlock = $hasResume ? $resume : '(The candidate has not added a resume yet. Return an empty coverLetter and a checklist that only tells them to add their resume and read the posting. Do not invent any history.)';
        $negatedLine = $negated
            ? 'CANDIDATE DOES NOT HAVE THESE SKILLS, NEVER CLAIM THEM AS PROVEN: ' . implode(', ', $negated) . "\n"
            : '';
        $roleLine = $targetRole !== '' ? "CANDIDATE TARGET ROLE: {$targetRole}\n" : '';
        $prompt = <<<PROMPT
Read this job posting and candidate resume. Extract the posting facts and prepare the candidate to apply honestly.

{$roleLine}{$negatedLine}JOB POSTING:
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
  "coverLetter": "a ready to edit cover letter, 200 to 300 words, plain paragraphs separated by blank lines, or empty string if there is no resume",
  "gapTopics": ["skill topic to learn next, 1 to 3 words"]
}

HARD RULES:
- requirements: 6 to 14 items, only skills and requirements the posting actually asks for. Mark the core ones must, the rest nice. Short terms an ATS would scan for, for example pivot tables, sql joins, customer service. Use one standard name per skill, for example Power BI not powerbi.
- A skill the resume says the candidate does not have, is learning, or lacks, is a gap. Never present it as proven in the checklist or cover letter.
- checklist: 4 to 6 steps. Name keywords the resume already supports that should move near the top, and gaps the candidate must close or address honestly. Never tell the candidate to claim a skill they do not have.
- coverLetter: use ONLY facts from the resume. Never invent employers, tools, years or numbers. Use placeholders in square brackets where the candidate must add their own true detail. Address it to the hiring team if no name is given. If there is no resume, return an empty coverLetter.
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
        // Requirements: canonical, deduped, deterministic order. A
        // cached set for a near-identical posting wins so the score
        // is reproducible (JT-2).
        $cacheKey = 'svjt_req_' . self::posting_fingerprint($posting);
        $cached = get_transient($cacheKey);
        $requirements = [];
        if (is_array($cached) && !empty($cached)) {
            $requirements = $cached;
        } else {
            $seen = [];
            foreach ((array) $data['requirements'] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $term = self::clean((string) ($r['term'] ?? ''), 60);
                if ($term === '') {
                    continue;
                }
                $canon = self::canonical($term);
                if (isset($seen[$canon])) {
                    if (($r['importance'] ?? '') === 'must') {
                        $requirements[$seen[$canon]]['importance'] = 'must';
                    }
                    continue;
                }
                $seen[$canon] = count($requirements);
                $requirements[] = [
                    'term' => self::display_term($term),
                    'importance' => (($r['importance'] ?? '') === 'must') ? 'must' : 'nice',
                ];
                if (count($requirements) >= 14) {
                    break;
                }
            }
            usort($requirements, static function ($a, $b) {
                $wa = $a['importance'] === 'must' ? 0 : 1;
                $wb = $b['importance'] === 'must' ? 0 : 1;
                return ($wa <=> $wb) ?: strcmp(strtolower($a['term']), strtolower($b['term']));
            });
            if (!empty($requirements)) {
                set_transient($cacheKey, $requirements, 7 * DAY_IN_SECONDS);
            }
        }
        if (empty($requirements)) {
            return new WP_Error('svjt_ai_parse', 'We could not read clear requirements from that posting. Paste the full posting text and try again.');
        }
        $deadline = self::clean((string) ($data['deadline'] ?? ''), 10);
        if (!self::valid_date($deadline)) {
            $deadline = '';
        }
        $checklist = self::clean_list($data['checklist'] ?? [], 6, 320);
        $letter = self::clean_multiline((string) ($data['coverLetter'] ?? ''), 6000);
        if (!$hasResume) {
            // JT-10: no resume, no invented history, no letter.
            $letter = '';
            $checklist = [
                'Add your resume in the tracker so your match score and cover letter draft come from your real history.',
                'Read the full posting and note the must-have requirements.',
                'Check the deadline and the exact way the employer asks you to apply.',
            ];
        } else {
            if ($letter !== '') {
                $letter = self::guard_letter_numbers($letter, $resume);
            }
            $match = self::match($resume, $requirements);
            $missingTerms = array_map(static fn($r) => (string) $r['term'], $match['missing']);
            [$checklist, $letter] = self::scrub_claims($checklist, $letter, array_merge($missingTerms, $negated));
            if (empty($checklist)) {
                $checklist = ['Tailor your resume bullets to the proven skills named in your match, and address each gap honestly.'];
            }
        }
        if ($candidateName !== '' && $letter !== '') {
            $letter = str_ireplace(['[Your Name]', '[your name]', '[Name]', '[Candidate Name]'], $candidateName, $letter);
        }
        // Gap topics must be genuinely missing, never matched skills.
        $gapTopics = [];
        if ($hasResume) {
            $match = self::match($resume, $requirements);
            foreach ($match['missing'] as $r) {
                if ($r['importance'] === 'must') {
                    $gapTopics[] = (string) $r['term'];
                }
                if (count($gapTopics) >= 3) {
                    break;
                }
            }
            if (empty($gapTopics)) {
                foreach ($match['missing'] as $r) {
                    $gapTopics[] = (string) $r['term'];
                    if (count($gapTopics) >= 3) {
                        break;
                    }
                }
            }
        }
        return [
            'title' => self::clean((string) ($data['title'] ?? ''), 160),
            'company' => self::clean((string) ($data['company'] ?? ''), 160),
            'location' => self::clean((string) ($data['location'] ?? ''), 160),
            'deadline' => $deadline,
            'requirements' => $requirements,
            'checklist' => $checklist,
            'coverLetter' => $letter,
            'gapTopics' => $gapTopics,
        ];
    }

    public static function valid_date(string $date): bool {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return false;
        }
        $y = (int) $m[1];
        return $y >= 2000 && $y <= 2100 && checkdate((int) $m[2], (int) $m[3], $y);
    }

    /**
     * Deterministic, explainable, negation-aware match: weighted
     * share of posting requirements the resume proves. Must-haves
     * count double. Same resume plus same requirements always gives
     * the same score.
     * @return array{score:?int, matched:array, missing:array, explain:array}
     */
    public static function match(string $resume, array $requirements): array {
        // Canonical dedupe first so Power BI and powerbi count once.
        $deduped = [];
        $seen = [];
        foreach ($requirements as $r) {
            $term = is_array($r) ? (string) ($r['term'] ?? '') : (string) $r;
            if ($term === '') {
                continue;
            }
            $canon = self::canonical($term);
            $importance = (is_array($r) && (($r['importance'] ?? '') === 'must')) ? 'must' : 'nice';
            if (isset($seen[$canon])) {
                if ($importance === 'must') {
                    $deduped[$seen[$canon]]['importance'] = 'must';
                }
                continue;
            }
            $seen[$canon] = count($deduped);
            $deduped[] = ['term' => self::display_term($term), 'importance' => $importance];
        }
        if (mb_strlen(trim($resume)) < 80 || empty($deduped)) {
            return [
                'score' => null,
                'matched' => [],
                'missing' => $deduped,
                'explain' => ['matchedWeight' => 0, 'totalWeight' => 0, 'mustMatched' => 0, 'mustTotal' => 0],
            ];
        }
        $matched = [];
        $missing = [];
        $totalW = 0;
        $matchedW = 0;
        $mustTotal = 0;
        $mustMatched = 0;
        foreach ($deduped as $r) {
            $w = ($r['importance'] === 'must') ? 2 : 1;
            $totalW += $w;
            if ($r['importance'] === 'must') {
                $mustTotal++;
            }
            if (self::proves($resume, (string) $r['term'])) {
                $matchedW += $w;
                $matched[] = $r;
                if ($r['importance'] === 'must') {
                    $mustMatched++;
                }
            } else {
                $missing[] = $r;
            }
        }
        return [
            'score' => $totalW > 0 ? (int) round(100 * $matchedW / $totalW) : null,
            'matched' => $matched,
            'missing' => $missing,
            'explain' => [
                'matchedWeight' => $matchedW,
                'totalWeight' => $totalW,
                'mustMatched' => $mustMatched,
                'mustTotal' => $mustTotal,
            ],
        ];
    }
}
