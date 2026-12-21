<?php
/**
 * Deterministic ATS keyword scoring for the Resume Builder.
 * Ported semantics from the verified Space: must weight 2, nice weight 1,
 * diacritic/case/punctuation-insensitive, word-boundary phrase matching with
 * plural tolerance and compact joined-spelling credit. No scattered-token
 * credit. Scores are always computed here, never asserted by the model.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_Scoring {

    /** Alias map: canonical term => list of equivalent surface forms. */
    private static function aliases(): array {
        return [
            'excel' => ['ms excel', 'microsoft excel'],
            'power bi' => ['powerbi', 'power-bi'],
            'pivot tables' => ['pivottables', 'pivot table', 'pivottable'],
            'sql' => ['mysql', 'postgresql', 'postgres', 'sql server', 't-sql', 'tsql'],
            'data cleaning' => ['cleaning data', 'data cleansing', 'cleaned data'],
            'data analysis' => ['analysing data', 'analyzing data', 'data analytics'],
            'communication' => ['communication skills', 'communicating'],
            'attention to detail' => ['detail-oriented', 'detail oriented', 'attention-to-detail'],
            'kpi reporting' => ['kpi reports', 'kpi dashboards', 'reporting kpis'],
            'google analytics' => ['ga4', 'google analytics 4'],
            'google tag manager' => ['gtm', 'tag manager'],
            'data visualization' => ['data visualisation', 'visualisation', 'visualization'],
            'dashboards' => ['dashboard'],
            'stakeholder management' => ['stakeholder engagement', 'managing stakeholders'],
            'a/b testing' => ['ab testing', 'a b testing', 'split testing'],
            'seo' => ['search engine optimization', 'search engine optimisation'],
            'meta ads' => ['facebook ads', 'meta advertising', 'facebook advertising'],
            'google ads' => ['google adwords', 'adwords', 'ppc'],
            'email marketing' => ['email campaigns'],
            'social media management' => ['social media marketing'],
            'project management' => ['managing projects', 'project delivery'],
            'python' => ['python programming'],
            'tableau' => ['tableau desktop'],
            'reporting' => ['reports', 'report'],
        ];
    }

    private static function stopwords(): array {
        return ['the','and','for','with','you','your','our','are','will','have','has','this','that','from','into','using','use','used','work','working','team','teams','skills','skill','experience','years','year','ability','strong','good','excellent','including','etc','per','all','any','who','can','job','role','candidate','required','requirements','knowledge','understanding','proficiency','proficient'];
    }

    /** Normalize: strip diacritics, lowercase, non [a-z0-9+#] to space, collapse. */
    public static function normalize(string $text): string {
        $t = $text;
        if (function_exists('iconv')) {
            $conv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t);
            if ($conv !== false) {
                $t = $conv;
            }
        }
        $t = strtolower($t);
        $t = preg_replace('/[^a-z0-9+#]+/', ' ', $t);
        $t = preg_replace('/\s+/', ' ', $t);
        return trim((string) $t);
    }

    /** @return string[] tokens of normalized text */
    public static function tokens(string $text): array {
        $n = self::normalize($text);
        if ($n === '') {
            return [];
        }
        return explode(' ', $n);
    }

    /** Singular/plural tolerant token equality (dashboard = dashboards, excel != excellent). */
    private static function token_eq(string $a, string $b): bool {
        if ($a === $b) {
            return true;
        }
        $strip = static function (string $w): string {
            if (strlen($w) > 3 && substr($w, -3) === 'ies') {
                return substr($w, 0, -3) . 'y';
            }
            if (strlen($w) > 2 && substr($w, -2) === 'es') {
                return substr($w, 0, -2);
            }
            if (strlen($w) > 1 && substr($w, -1) === 's') {
                return substr($w, 0, -1);
            }
            return $w;
        };
        return $strip($a) === $strip($b);
    }

    /** Does $term (canonical or alias) appear in $haystackTokens as consecutive tokens? */
    private static function phrase_in_tokens(array $termTokens, array $haystackTokens): bool {
        $tn = count($termTokens);
        $hn = count($haystackTokens);
        if ($tn === 0 || $hn === 0 || $tn > $hn) {
            return false;
        }
        for ($i = 0; $i <= $hn - $tn; $i++) {
            $ok = true;
            for ($j = 0; $j < $tn; $j++) {
                if (!self::token_eq($termTokens[$j], $haystackTokens[$i + $j])) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /** Compact joined-spelling credit within a 4-token window (pivottables = pivot tables). */
    private static function compact_in_tokens(string $term, array $haystackTokens): bool {
        $compact = str_replace(' ', '', self::normalize($term));
        if ($compact === '') {
            return false;
        }
        $hn = count($haystackTokens);
        for ($i = 0; $i < $hn; $i++) {
            $joined = '';
            for ($j = $i; $j < min($hn, $i + 4); $j++) {
                $joined .= $haystackTokens[$j];
                if ($joined === $compact) {
                    return true;
                }
                if (strlen($joined) > strlen($compact)) {
                    break;
                }
            }
        }
        return false;
    }

    /** All surface forms to try for a canonical term. */
    private static function forms_for(string $term): array {
        $norm = self::normalize($term);
        $forms = [$norm];
        // "Power BI dashboards" evidences the Power BI skill: also try the
        // term without the trailing artifact noun.
        foreach ([' dashboards', ' dashboard'] as $suffix) {
            if (str_ends_with($norm, $suffix)) {
                $forms[] = substr($norm, 0, -strlen($suffix));
            }
        }
        foreach (self::aliases() as $canon => $alts) {
            $canonN = self::normalize($canon);
            $altN = array_map(static fn($a) => self::normalize($a), $alts);
            if ($norm === $canonN) {
                $forms = array_merge($forms, $altN);
            } elseif (in_array($norm, $altN, true)) {
                $forms[] = $canonN;
                $forms = array_merge($forms, $altN);
            }
        }
        return array_values(array_unique(array_filter($forms)));
    }

    /** Is the keyword evidenced in the text? */
    public static function matches(string $term, string $text): bool {
        $hay = self::tokens($text);
        return self::matches_tokens($term, $hay);
    }

    public static function matches_tokens(string $term, array $haystackTokens): bool {
        foreach (self::forms_for($term) as $form) {
            $ft = self::tokens($form);
            if (self::phrase_in_tokens($ft, $haystackTokens)) {
                return true;
            }
            if (self::compact_in_tokens($form, $haystackTokens)) {
                return true;
            }
        }
        return false;
    }

    /** Precomputed token forms for a term (for fast repeated matching). */
    public static function term_forms(string $term): array {
        $out = [];
        foreach (self::forms_for($term) as $form) {
            $out[] = ['tokens' => self::tokens($form), 'form' => $form];
        }
        return $out;
    }

    /** Match precomputed forms against haystack tokens. */
    public static function matches_forms(array $forms, array $haystackTokens): bool {
        foreach ($forms as $f) {
            if (self::phrase_in_tokens($f['tokens'], $haystackTokens)) {
                return true;
            }
            if (self::compact_in_tokens($f['form'], $haystackTokens)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Dedupe keywords by normalized term, drop <2 chars, must beats nice, cap 24.
     * @param array $keywords list of ['term'=>string,'importance'=>'must'|'nice']
     */
    public static function dedupe_keywords(array $keywords): array {
        $byNorm = [];
        foreach ($keywords as $kw) {
            $term = trim((string) ($kw['term'] ?? ''));
            $imp = (($kw['importance'] ?? 'nice') === 'must') ? 'must' : 'nice';
            $norm = self::normalize($term);
            if (strlen($norm) < 2) {
                continue;
            }
            if (in_array($norm, self::stopwords(), true)) {
                continue;
            }
            if (!isset($byNorm[$norm])) {
                $byNorm[$norm] = ['term' => $term, 'importance' => $imp];
            } elseif ($imp === 'must') {
                $byNorm[$norm]['importance'] = 'must';
            }
        }
        return array_slice(array_values($byNorm), 0, 24);
    }

    /**
     * Score text against keywords.
     * @return array{score:?int, matched:array, missing:array}
     */
    public static function score(string $text, array $keywords): array {
        $keywords = self::dedupe_keywords($keywords);
        if (empty($keywords)) {
            return ['score' => null, 'matched' => [], 'missing' => []];
        }
        $hay = self::tokens($text);
        $totalW = 0;
        $matchedW = 0;
        $matched = [];
        $missing = [];
        foreach ($keywords as $kw) {
            $w = ($kw['importance'] === 'must') ? 2 : 1;
            $totalW += $w;
            if (self::matches_tokens($kw['term'], $hay)) {
                $matchedW += $w;
                $matched[] = $kw;
            } else {
                $missing[] = $kw;
            }
        }
        $score = $totalW > 0 ? (int) round(100 * $matchedW / $totalW) : null;
        return ['score' => $score, 'matched' => $matched, 'missing' => $missing];
    }

    /** Gaps = keywords absent from current resume text, must-first. */
    public static function gaps(string $resumeText, array $keywords): array {
        $res = self::score($resumeText, $keywords);
        $missing = $res['missing'];
        usort($missing, static function ($a, $b) {
            $wa = ($a['importance'] === 'must') ? 0 : 1;
            $wb = ($b['importance'] === 'must') ? 0 : 1;
            return $wa <=> $wb;
        });
        return $missing;
    }

    /** Build the scorable text from a structured resume (excludes email/phone/links). */
    public static function resume_text(array $resume): string {
        $parts = [];
        $parts[] = (string) ($resume['name'] ?? '');
        $parts[] = (string) ($resume['headline'] ?? '');
        $parts[] = (string) ($resume['location'] ?? '');
        $parts[] = (string) ($resume['summary'] ?? '');
        $parts[] = implode(', ', array_map('strval', (array) ($resume['skills'] ?? [])));
        foreach ((array) ($resume['experience'] ?? []) as $job) {
            $parts[] = (string) ($job['role'] ?? '');
            $parts[] = (string) ($job['company'] ?? '');
            $parts[] = (string) ($job['dates'] ?? '');
            $parts[] = (string) ($job['location'] ?? '');
            $parts[] = implode("\n", array_map('strval', (array) ($job['bullets'] ?? [])));
        }
        foreach ((array) ($resume['education'] ?? []) as $ed) {
            $parts[] = (string) ($ed['school'] ?? '');
            $parts[] = (string) ($ed['credential'] ?? '');
            $parts[] = (string) ($ed['dates'] ?? '');
            $parts[] = (string) ($ed['details'] ?? '');
        }
        $parts[] = implode(', ', array_map('strval', (array) ($resume['certifications'] ?? [])));
        foreach ((array) ($resume['projects'] ?? []) as $pr) {
            $parts[] = (string) ($pr['name'] ?? '');
            $parts[] = (string) ($pr['description'] ?? '');
            $parts[] = implode(', ', array_map('strval', (array) ($pr['tools'] ?? [])));
        }
        $parts[] = implode(', ', array_map('strval', (array) ($resume['languages'] ?? [])));
        return implode("\n", array_filter($parts, static fn($p) => trim((string) $p) !== ''));
    }

    /** Full derived computation for a translation: scores, chips, gaps. */
    public static function derive(string $originalText, array $resume, array $keywords): array {
        $keywords = self::dedupe_keywords($keywords);
        $before = self::score($originalText, $keywords);
        $afterText = self::resume_text($resume);
        $after = self::score($afterText, $keywords);
        $chips = [];
        $matchedAfterNorms = [];
        foreach ($after['matched'] as $m) {
            $matchedAfterNorms[self::normalize($m['term'])] = true;
        }
        foreach ($keywords as $kw) {
            $chips[] = [
                'term' => $kw['term'],
                'importance' => $kw['importance'],
                'matched' => isset($matchedAfterNorms[self::normalize($kw['term'])]),
            ];
        }
        return [
            'scoreBefore' => $before['score'],
            'scoreAfter' => $after['score'],
            'keywords' => $keywords,
            'chips' => $chips,
            'gaps' => self::gaps($afterText, $keywords),
        ];
    }
}
