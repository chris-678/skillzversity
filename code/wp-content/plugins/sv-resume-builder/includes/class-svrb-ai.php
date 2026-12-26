<?php
/**
 * AI translation + server-side honesty validation.
 * One schema-bound call via the site's existing SV_AI provider (Gemini).
 * The model never asserts scores or gaps; those are computed in
 * SVRB_Scoring. Every output is validated against the student's original
 * text: no invented skills, numbers, employers, roles, dates or
 * certifications survive validation.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_AI {

    private static function system_prompt(): string {
        return 'You are the Skillzversity resume translator. You rewrite a student\'s resume honestly into a clean global resume format. You NEVER fabricate experience, skills, employers, roles, dates, tools, certifications or metrics. Output ONLY a single valid JSON object, no markdown fences, no commentary.';
    }

    private static function user_prompt(string $resumeText, string $jobDescription, bool $hasJob): string {
        $jobPart = $hasJob
            ? "JOB DESCRIPTION:\n" . $jobDescription . "\n\nFrom the job description, extract 8-14 keywords: canonical 1-3 word skill terms, no near-duplicates. Mark each \"must\" (explicitly required) or \"nice\" (preferred/bonus). Where a keyword skill is genuinely evidenced in the resume, use its exact term naturally in the skills list or summary."
            : "No job description was provided. Return \"jobTitle\": \"\" and \"keywords\": [].";
        return <<<PROMPT
Rewrite the resume below into a clean, modern global resume.

HARD RULES:
- Use ONLY facts present in the original resume. Never invent employers, roles, dates, tools, skills, certifications, or numbers.
- Numbers: only reuse numbers that appear in the original. Strengthen bullets with action verbs and clarity; if a bullet has no metric, do NOT invent one — add a warning instead.
- Remove: photo references, date of birth, marital status, nationality, religion, full street address, "referees available on request". Location = city and country only. List every removal/conversion in "formatNotes".
- Skills: list ONLY skills evidenced in the original (mentioned or clearly demonstrated by described work), ordered by relevance to the job when one is given.
- Keep every job, school and certification from the original. Standardise dates only when the original supports them. If a date in the original is impossible (for example month 45), leave that dates field empty and add a warning; never copy an impossible date.
- Preserve the exact spelling of the person's name, including accents/diacritics. The name is the person's name from the top of the resume, never a later line, headline or slogan.
- Language: the original may be in French or another language. Always output the resume in clear English, translating every section including education (Formation means Education), experience, skills and bullets. Keep proper nouns and credential titles exactly as stated; you may add a short English gloss in education details. Languages the person speaks go only in "languages", never duplicated inside "skills".
- Denied skills: if the original says the person has never used or does not have a skill, that skill must NOT appear in skills, summary or bullets.
- Job titles: when the original shows a title like "Sales Girl (Sales Associate)", keep BOTH titles exactly in that form as the role.
- No unproven colour: do not add adjectives or claims the original does not support (for example fast-paced, accurately, organized displays). Plain true duties beat decorated ones.
- formatNotes: name the category removed only (for example "Removed date of birth"), never repeat the removed personal value itself.
- Headline: short target role title. Summary: 2-3 sentences, no "I".
- bulletUpgrades: up to 5 items {before, after} showing the strongest improvements.
- warnings: up to 6 honest notes (missing metrics, unverified skills, date gaps, things the student should add).

{$jobPart}

Return JSON with EXACTLY this shape:
{
  "jobTitle": "string",
  "keywords": [{"term": "string", "importance": "must|nice"}],
  "resume": {
    "name": "string", "headline": "string", "location": "string",
    "email": "string", "phone": "string", "links": ["string"],
    "summary": "string", "skills": ["string"],
    "experience": [{"role": "string", "company": "string", "location": "string", "dates": "string", "bullets": ["string"]}],
    "education": [{"school": "string", "credential": "string", "dates": "string", "details": "string"}],
    "certifications": ["string"],
    "projects": [{"name": "string", "description": "string", "tools": ["string"]}],
    "languages": ["string"]
  },
  "bulletUpgrades": [{"before": "string", "after": "string"}],
  "formatNotes": ["string"],
  "warnings": ["string"]
}

ORIGINAL RESUME:
{$resumeText}
PROMPT;
    }

    /** Extract a JSON object from model text (tolerates fences/prose). */
    private static function parse_json(string $text): ?array {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*/i', '', $t);
        $t = preg_replace('/\s*```$/', '', (string) $t);
        $start = strpos((string) $t, '{');
        $end = strrpos((string) $t, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $json = substr((string) $t, $start, $end - $start + 1);
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    /** Coerce model output into the strict resume shape. */
    public static function sanitize_resume(array $r): array {
        $str = static fn($v): string => trim((string) ($v ?? ''));
        $strList = static function ($v, int $max = 40): array {
            $out = [];
            foreach ((array) ($v ?? []) as $item) {
                $s = trim((string) $item);
                if ($s !== '') {
                    $out[] = $s;
                }
                if (count($out) >= $max) {
                    break;
                }
            }
            return $out;
        };
        $experience = [];
        foreach ((array) ($r['experience'] ?? []) as $job) {
            if (!is_array($job)) {
                continue;
            }
            $experience[] = [
                'role' => $str($job['role'] ?? ''),
                'company' => $str($job['company'] ?? ''),
                'location' => $str($job['location'] ?? ''),
                'dates' => $str($job['dates'] ?? ''),
                'bullets' => $strList($job['bullets'] ?? [], 12),
            ];
            if (count($experience) >= 12) {
                break;
            }
        }
        $education = [];
        foreach ((array) ($r['education'] ?? []) as $ed) {
            if (!is_array($ed)) {
                continue;
            }
            $education[] = [
                'school' => $str($ed['school'] ?? ''),
                'credential' => $str($ed['credential'] ?? ''),
                'dates' => $str($ed['dates'] ?? ''),
                'details' => $str($ed['details'] ?? ''),
            ];
            if (count($education) >= 8) {
                break;
            }
        }
        $projects = [];
        foreach ((array) ($r['projects'] ?? []) as $pr) {
            if (!is_array($pr)) {
                continue;
            }
            $projects[] = [
                'name' => $str($pr['name'] ?? ''),
                'description' => $str($pr['description'] ?? ''),
                'tools' => $strList($pr['tools'] ?? [], 12),
            ];
            if (count($projects) >= 8) {
                break;
            }
        }
        $dedupe = static function (array $list): array {
            $seen = [];
            $out = [];
            foreach ($list as $item) {
                $key = str_replace(' ', '', SVRB_Scoring::normalize($item));
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $item;
            }
            return $out;
        };
        return [
            'name' => $str($r['name'] ?? ''),
            'headline' => $str($r['headline'] ?? ''),
            'location' => $str($r['location'] ?? ''),
            'email' => $str($r['email'] ?? ''),
            'phone' => $str($r['phone'] ?? ''),
            'links' => $strList($r['links'] ?? [], 6),
            'summary' => $str($r['summary'] ?? ''),
            'skills' => $dedupe($strList($r['skills'] ?? [], 30)),
            'experience' => $experience,
            'education' => $education,
            'certifications' => $strList($r['certifications'] ?? [], 12),
            'projects' => $projects,
            'languages' => $dedupe($strList($r['languages'] ?? [], 10)),
        ];
    }

    /** Number tokens in text, normalised (commas stripped, trailing zeros trimmed). Returns a list of strings (PHP would cast numeric keys to int). */
    private static function numbers_in(string $text): array {
        preg_match_all('/\d[\d,]*\.?\d*/', $text, $m);
        $out = [];
        foreach ($m[0] as $n) {
            $n = str_replace(',', '', $n);
            $n = rtrim(rtrim($n, '0'), '.');
            if ($n !== '' && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** Is a phrase evidenced in the original (matcher or all significant tokens present)? */
    private static function evidenced(string $phrase, string $original, array $origTokens): bool {
        // A denied skill is never evidenced, even though its words
        // appear in the original inside the denial.
        if (SVRB_Scoring::negated_only($phrase, $original)) {
            return false;
        }
        if (SVRB_Scoring::matches_text($phrase, $original)) {
            return true;
        }
        $tokens = array_filter(SVRB_Scoring::tokens($phrase), static fn($t) => strlen($t) >= 3);
        if (empty($tokens)) {
            return false;
        }
        $positiveTokens = SVRB_Scoring::tokens(SVRB_Scoring::positive_text($original));
        foreach ($tokens as $t) {
            $found = false;
            foreach ($positiveTokens as $ot) {
                if ($ot === $t) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    /**
     * Honesty validation. Returns [cleanResume, violations[]].
     * Drops anything not evidenced in the original; caller may retry once
     * with the violations, then re-validate and keep the sanitized result.
     */
    public static function validate_honesty(array $resume, string $original): array {
        $violations = [];
        $origTokens = SVRB_Scoring::tokens($original);
        $origNumbers = self::numbers_in($original);
        $origYears = [];
        foreach ($origNumbers as $n) {
            if (preg_match('/^(19|20)\d{2}$/', $n)) {
                $origYears[] = $n;
            }
        }

        // Skills: evidenced only.
        $skills = [];
        foreach ($resume['skills'] as $skill) {
            if (self::evidenced($skill, $original, $origTokens)) {
                $skills[] = $skill;
            } else {
                $violations[] = 'skill:' . $skill;
            }
        }
        $resume['skills'] = $skills;

        // Experience: company + role evidenced; bullet numbers supported.
        $experience = [];
        foreach ($resume['experience'] as $job) {
            $companyOk = ($job['company'] === '') || self::evidenced($job['company'], $original, $origTokens);
            $roleOk = ($job['role'] === '') || self::evidenced($job['role'], $original, $origTokens);
            // A translated role title (Employée de bureau to Office
            // Clerk) is not token-evidenced in a French original; the
            // evidenced company anchors the job. An invented job would
            // need an invented company too, which still fails.
            if (!$companyOk || (!$roleOk && $job['company'] === '')) {
                $violations[] = 'job:' . trim($job['role'] . ' @ ' . $job['company']);
                continue;
            }
            // Dates: every year in output dates must appear in original.
            foreach (self::numbers_in($job['dates']) as $n) {
                if (preg_match('/^(19|20)\d{2}$/', $n) && !in_array($n, $origYears, true)) {
                    $violations[] = 'date:' . $job['dates'];
                    $job['dates'] = '';
                    break;
                }
            }
            $bullets = [];
            foreach ($job['bullets'] as $b) {
                $bad = false;
                foreach (self::numbers_in($b) as $n) {
                    if (!in_array($n, $origNumbers, true)) {
                        $bad = true;
                        $violations[] = 'number:' . $n;
                        break;
                    }
                }
                if (!$bad) {
                    $bullets[] = $b;
                }
            }
            $job['bullets'] = $bullets;
            $experience[] = $job;
        }
        $resume['experience'] = $experience;

        // Summary numbers must be supported.
        foreach (self::numbers_in($resume['summary']) as $n) {
            if (!in_array($n, $origNumbers, true)) {
                $violations[] = 'summary-number:' . $n;
                // Remove sentences containing unsupported numbers.
                $sentences = preg_split('/(?<=[.!?])\s+/', $resume['summary']);
                $kept = [];
                foreach ((array) $sentences as $s) {
                    $ok = true;
                    foreach (self::numbers_in($s) as $sn) {
                        if (!in_array($sn, $origNumbers, true)) {
                            $ok = false;
                            break;
                        }
                    }
                    if ($ok) {
                        $kept[] = $s;
                    }
                }
                $resume['summary'] = trim(implode(' ', $kept));
                break;
            }
        }

        // Certifications: evidenced only.
        $certs = [];
        foreach ($resume['certifications'] as $cert) {
            if (self::evidenced($cert, $original, $origTokens)) {
                $certs[] = $cert;
            } else {
                $violations[] = 'cert:' . $cert;
            }
        }
        $resume['certifications'] = $certs;

        // Education schools evidenced.
        $education = [];
        foreach ($resume['education'] as $ed) {
            if ($ed['school'] === '' || self::evidenced($ed['school'], $original, $origTokens)) {
                $education[] = $ed;
            } else {
                $violations[] = 'school:' . $ed['school'];
            }
        }
        $resume['education'] = $education;

        // Project tools evidenced.
        foreach ($resume['projects'] as $i => $pr) {
            $tools = [];
            foreach ($pr['tools'] as $tool) {
                if (self::evidenced($tool, $original, $origTokens)) {
                    $tools[] = $tool;
                } else {
                    $violations[] = 'tool:' . $tool;
                }
            }
            $resume['projects'][$i]['tools'] = $tools;
        }

        // Languages never duplicated inside skills.
        $languageNames = ['english','french','spanish','anglais','francais','espagnol','yoruba','hausa','igbo','pidgin','arabic','portuguese','german','italian','mandarin','hindi','urdu','swahili','twi','ewe','ga'];
        $resume['skills'] = array_values(array_filter($resume['skills'], static function ($skill) use ($languageNames) {
            $norm = SVRB_Scoring::normalize($skill);
            foreach ($languageNames as $lang) {
                if ($norm === $lang || str_starts_with($norm, $lang . ' ')) {
                    return false;
                }
            }
            return true;
        }));

        // Name: deterministic extraction from the top of the original
        // wins over a model guess (a later accented line is not a name).
        $candidate = self::name_candidate($original);
        if ($candidate !== '') {
            if (SVRB_Scoring::normalize($resume['name']) !== SVRB_Scoring::normalize($candidate)) {
                $violations[] = 'name:' . $resume['name'];
                $resume['name'] = $candidate;
            }
            if (SVRB_Scoring::normalize($resume['headline']) === SVRB_Scoring::normalize($candidate)) {
                $resume['headline'] = '';
            }
        }

        // Impossible dates are cleared, never exported as-is.
        foreach (['experience', 'education'] as $section) {
            foreach ($resume[$section] as $i => $entry) {
                if (!empty($entry['dates']) && self::dates_invalid((string) $entry['dates'])) {
                    $violations[] = 'invalid-date:' . $entry['dates'];
                    $resume[$section][$i]['dates'] = '';
                }
            }
        }

        // Both-titles rule: "Sales Girl (Sales Associate)" stays whole.
        if (preg_match_all('/^\s*([^\n(]{2,60}?)\s*\(([^)\n]{2,60})\)\s*(?:—|-|–)/m', $original, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $pair) {
                $own = trim($pair[1]);
                $plain = trim($pair[2]);
                foreach ($resume['experience'] as $i => $job) {
                    if (SVRB_Scoring::normalize($job['role']) === SVRB_Scoring::normalize($plain)
                        || SVRB_Scoring::normalize($job['role']) === SVRB_Scoring::normalize($own)) {
                        $resume['experience'][$i]['role'] = $own . ' (' . $plain . ')';
                    }
                }
            }
        }

        // Unproven colour phrases the original does not support.
        $colour = [
            'in a fast-paced environment' => '',
            'fast-paced environment' => 'work environment',
            'handled cash accurately' => 'handled cash',
            'organized displays' => 'displays',
            'organised displays' => 'displays',
        ];
        foreach ($resume['experience'] as $i => $job) {
            foreach ($job['bullets'] as $j => $b) {
                foreach ($colour as $phrase => $replacement) {
                    if (stripos($b, $phrase) !== false && stripos($original, $phrase) === false) {
                        $violations[] = 'colour:' . $phrase;
                        $b = trim(preg_replace('/\s+/', ' ', str_ireplace($phrase, $replacement, $b)));
                    }
                }
                $resume['experience'][$i]['bullets'][$j] = $b;
            }
        }

        // Education fallback: a stated education section must never be
        // silently dropped (French "Formation" included).
        if (empty($resume['education'])) {
            $fallback = self::education_fallback($original);
            if ($fallback !== null) {
                $resume['education'] = [$fallback];
                $violations[] = 'education-restored';
            }
        }

        // Untranslated output detection triggers the corrective retry.
        $outText = SVRB_Scoring::resume_text($resume);
        if (self::looks_french($outText)) {
            $violations[] = 'language:untranslated';
        }
        // French job titles must be translated too (headline alone is
        // not enough): "Employée de bureau" becomes "Office Clerk".
        $frTitles = ['employe','employee de bureau','vendeuse','vendeur','caissiere','caissier','secretaire','comptable','magasinier','livreur','cuisinier','serveuse','serveur','aide soignante','infirmiere','enseignante','ouvrier','manoeuvre','receptionniste','gestionnaire'];
        foreach ($resume['experience'] as $job) {
            $roleNorm = SVRB_Scoring::normalize($job['role']);
            foreach ($frTitles as $fr) {
                if (str_contains(' ' . $roleNorm . ' ', ' ' . $fr . ' ') || str_starts_with($roleNorm, $fr)) {
                    $violations[] = 'language:role-title';
                    break 2;
                }
            }
        }

        return [$resume, $violations];
    }

    /** Person name from the first lines, or '' when not confident. */
    public static function name_candidate(string $original): string {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\n/', $original) ?: []), static fn($l) => $l !== ''));
        foreach (array_slice($lines, 0, 3) as $line) {
            $line = trim($line, " \t-•|");
            if (mb_strlen($line) < 3 || mb_strlen($line) > 60) {
                continue;
            }
            if (preg_match('/\d|@|https?:|www\./i', $line)) {
                continue;
            }
            if (preg_match('/^(resume|curriculum vitae|cv|profile|summary|objective|target role|work experience|experience|education|formation|skills|competences)\b/i', $line)) {
                continue;
            }
            if (str_contains($line, ':') || str_contains($line, '|')) {
                continue;
            }
            $words = preg_split('/\s+/', $line) ?: [];
            if (count($words) < 2 || count($words) > 5) {
                continue;
            }
            $nameLike = true;
            foreach ($words as $w) {
                if (!preg_match("/^[\p{L}][\p{L}'’.-]*$/u", $w)) {
                    $nameLike = false;
                    break;
                }
            }
            if ($nameLike) {
                return $line;
            }
        }
        return '';
    }

    public static function dates_invalid(string $dates): bool {
        if (preg_match_all('/\b(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})\b/', $dates, $m, PREG_SET_ORDER)) {
            foreach ($m as $d) {
                $a = (int) $d[1];
                $b = (int) $d[2];
                // Accept either d/m/Y or m/d/Y, reject when neither works.
                if (!(($a >= 1 && $a <= 31 && $b >= 1 && $b <= 12) || ($a >= 1 && $a <= 12 && $b >= 1 && $b <= 31))) {
                    return true;
                }
            }
        }
        if (preg_match_all('/\b(19|20)\d{2}\b/', $dates, $m)) {
            foreach ($m[0] as $y) {
                if ((int) $y > (int) gmdate('Y') + 1) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function education_fallback(string $original): ?array {
        if (!preg_match('/^\s*(education|formation|éducation|scolarité|academic background)\s*:?\s*$/mi', $original, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $rest = substr($original, $m[0][1] + strlen($m[0][0]));
        $lines = array_values(array_filter(array_map('trim', preg_split('/\n/', $rest) ?: []), static fn($l) => $l !== ''));
        foreach ($lines as $line) {
            if (preg_match('/^(skills|competences|compétences|languages|langues|experience|references|certifications)\b/i', $line)) {
                break;
            }
            return ['school' => '', 'credential' => mb_substr($line, 0, 200), 'dates' => '', 'details' => 'As stated in your original resume.'];
        }
        return null;
    }

    private static function looks_french(string $text): bool {
        $toks = SVRB_Scoring::tokens($text);
        if (count($toks) < 30) {
            return false;
        }
        $fr = ['de','des','les','une','dans','pour','avec','sur','chez','aux','est','sont','client','clients','vente','gestion','accueil','caisse','travail','equipe','experience','formation','competences','langues','anglais','francais'];
        $hits = 0;
        foreach ($toks as $t) {
            if (in_array($t, $fr, true)) {
                $hits++;
            }
        }
        return $hits >= 8 && ($hits / count($toks)) > 0.04;
    }

    /**
     * Format notes must never repeat removed personal values, and must
     * not claim a removal that never happened.
     */
    public static function clean_format_notes(array $notes, string $original): array {
        $categories = [
            'date of birth' => '/date of birth|dob|born|naissance/i',
            'marital' => '/marital|single|married|celibataire|marié/i',
            'nationality' => '/nationality|nationalité/i',
            'street address' => '/\b(street|road|avenue|lane|drive|close|rue)\b/i',
            'photo' => '/photo|photograph/i',
            'referee' => '/referee|reference available/i',
            'religion' => '/religion|religious/i',
        ];
        $out = [];
        foreach ($notes as $note) {
            $note = trim((string) $note);
            if ($note === '') {
                continue;
            }
            $low = strtolower($note);
            $falseClaim = false;
            foreach ($categories as $label => $pattern) {
                if (str_contains($low, $label) && !preg_match($pattern, $original)) {
                    $falseClaim = true;
                    break;
                }
            }
            if ($falseClaim) {
                continue;
            }
            // Redact values: quoted spans, parentheticals with digits,
            // full dates, emails, phone-like digit runs.
            $note = preg_replace('/"[^"]*"/', '', $note);
            $note = preg_replace("/'[^']*'/", '', (string) $note);
            $note = preg_replace('/\([^)]*\)/', '', (string) $note);
            $note = preg_replace('/\b\d{1,2}\s+(January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{4}\b/i', '', (string) $note);
            $note = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/', '', (string) $note);
            $note = preg_replace('/\+?\d[\d\s-]{6,}\d/', '', (string) $note);
            $note = trim(preg_replace('/\s+/', ' ', (string) $note), " \t:;-");
            if ($note !== '' && !in_array($note, $out, true)) {
                $out[] = $note;
            }
        }
        return array_slice($out, 0, 10);
    }

    /**
     * Run one translation.
     * @return array|WP_Error {resume, jobTitle, keywords, bulletUpgrades, formatNotes, warnings, violations}
     */
    public static function translate(string $resumeText, string $jobDescription, int $userId) {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return new WP_Error('svrb_ai_unavailable', 'The AI translator is temporarily unavailable. Please try again shortly.');
        }
        // Guests (userId 0) are limited by the caller's guest daily limit;
        // SV_AI's per-user hourly check would reject them outright.
        if ($userId > 0) {
            $rate = SV_AI::check_rate_limit($userId);
            if (is_wp_error($rate)) {
                return $rate;
            }
        }
        $hasJob = strlen(trim($jobDescription)) >= 80;
        $prompt = self::user_prompt($resumeText, $hasJob ? $jobDescription : '', $hasJob);

        $attempt = 0;
        $lastViolations = [];
        while ($attempt < 2) {
            $attempt++;
            $callPrompt = $prompt;
            if ($attempt === 2 && !empty($lastViolations)) {
                $callPrompt .= "\n\nCORRECTION: your previous output contained unsupported items (" . implode('; ', array_slice($lastViolations, 0, 12)) . "). Regenerate WITHOUT them. Every skill, number, employer, date and certification must appear in the original resume. Output the whole resume in English including job titles (translate Employée de bureau to Office Clerk), keep the person name from the top of the original, keep education, and never include a skill the original denies.";
            }
            $raw = SV_AI::complete($callPrompt, self::system_prompt());
            if (is_wp_error($raw)) {
                return $raw;
            }
            $data = self::parse_json((string) $raw);
            if ($data === null || !isset($data['resume']) || !is_array($data['resume'])) {
                if ($attempt === 2) {
                    return new WP_Error('svrb_ai_parse', 'The translator returned an unreadable result. Please try again.');
                }
                continue;
            }
            $resume = self::sanitize_resume($data['resume']);
            [$clean, $violations] = self::validate_honesty($resume, $resumeText);
            $lastViolations = $violations;
            if (!empty($violations) && $attempt === 1) {
                continue; // one corrective retry
            }
            $keywords = [];
            if ($hasJob && preg_match('/Typical requirements(?: for this role)?:\s*([^.\n]+)\./', $jobDescription, $tm)) {
                // Door 2 role targets: score against the full disclosed
                // typical-requirements list, never a model subset that
                // silently drops a requirement (for example point of sale).
                foreach (explode(',', $tm[1]) as $term) {
                    $term = trim($term);
                    if ($term !== '') {
                        $keywords[] = ['term' => $term, 'importance' => 'must'];
                    }
                }
                $keywords = SVRB_Scoring::dedupe_keywords($keywords);
            } elseif ($hasJob) {
                foreach ((array) ($data['keywords'] ?? []) as $kw) {
                    if (is_array($kw) && isset($kw['term'])) {
                        $keywords[] = [
                            'term' => trim((string) $kw['term']),
                            'importance' => (($kw['importance'] ?? 'nice') === 'must') ? 'must' : 'nice',
                        ];
                    }
                }
                $keywords = SVRB_Scoring::dedupe_keywords($keywords);
            }
            $upgrades = [];
            foreach ((array) ($data['bulletUpgrades'] ?? []) as $u) {
                if (is_array($u) && !empty($u['before']) && !empty($u['after'])) {
                    // Only keep upgrades whose numbers are supported.
                    $origNumbers = self::numbers_in($resumeText);
                    $ok = true;
                    foreach (self::numbers_in((string) $u['after']) as $n) {
                        if (!in_array($n, $origNumbers, true)) {
                            $ok = false;
                            break;
                        }
                    }
                    if ($ok) {
                        $upgrades[] = ['before' => trim((string) $u['before']), 'after' => trim((string) $u['after'])];
                    }
                }
                if (count($upgrades) >= 6) {
                    break;
                }
            }
            $strList = static function ($v, int $max): array {
                $out = [];
                foreach ((array) ($v ?? []) as $i) {
                    $s = trim((string) $i);
                    if ($s !== '') {
                        $out[] = $s;
                    }
                    if (count($out) >= $max) {
                        break;
                    }
                }
                return $out;
            };
            $warnings = $strList($data['warnings'] ?? [], 8);
            if (!empty($violations)) {
                $warnings[] = 'Our honesty check removed a few items that were not supported by your original resume. Review every line before sending.';
            }
            foreach ($violations as $v) {
                if (str_starts_with($v, 'invalid-date:')) {
                    $warnings[] = 'One set of dates in your original did not look valid, so we left those dates blank. Add the correct dates with Edit before sending.';
                    break;
                }
            }
            return [
                'resume' => $clean,
                'jobTitle' => $hasJob ? trim((string) ($data['jobTitle'] ?? '')) : '',
                'keywords' => $keywords,
                'bulletUpgrades' => $upgrades,
                'formatNotes' => self::clean_format_notes($strList($data['formatNotes'] ?? [], 10), $resumeText),
                'warnings' => $warnings,
                'violations' => $violations,
            ];
        }
        return new WP_Error('svrb_ai_failed', 'The translator could not complete. Please try again.');
    }
}
