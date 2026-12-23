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
- Keep every job, school and certification from the original. Standardise dates only when the original supports them.
- Preserve the exact spelling of the person's name, including accents/diacritics.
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
        return [
            'name' => $str($r['name'] ?? ''),
            'headline' => $str($r['headline'] ?? ''),
            'location' => $str($r['location'] ?? ''),
            'email' => $str($r['email'] ?? ''),
            'phone' => $str($r['phone'] ?? ''),
            'links' => $strList($r['links'] ?? [], 6),
            'summary' => $str($r['summary'] ?? ''),
            'skills' => $strList($r['skills'] ?? [], 30),
            'experience' => $experience,
            'education' => $education,
            'certifications' => $strList($r['certifications'] ?? [], 12),
            'projects' => $projects,
            'languages' => $strList($r['languages'] ?? [], 10),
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
        if (SVRB_Scoring::matches_tokens($phrase, $origTokens)) {
            return true;
        }
        $tokens = array_filter(SVRB_Scoring::tokens($phrase), static fn($t) => strlen($t) >= 3);
        if (empty($tokens)) {
            return false;
        }
        foreach ($tokens as $t) {
            $found = false;
            foreach ($origTokens as $ot) {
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
            if (!$companyOk || !$roleOk) {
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

        return [$resume, $violations];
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
                $callPrompt .= "\n\nCORRECTION: your previous output contained unsupported items (" . implode('; ', array_slice($lastViolations, 0, 12)) . "). Regenerate WITHOUT them. Every skill, number, employer, date and certification must appear in the original resume.";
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
            if ($hasJob) {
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
            return [
                'resume' => $clean,
                'jobTitle' => $hasJob ? trim((string) ($data['jobTitle'] ?? '')) : '',
                'keywords' => $keywords,
                'bulletUpgrades' => $upgrades,
                'formatNotes' => $strList($data['formatNotes'] ?? [], 10),
                'warnings' => $warnings,
                'violations' => $violations,
            ];
        }
        return new WP_Error('svrb_ai_failed', 'The translator could not complete. Please try again.');
    }
}
