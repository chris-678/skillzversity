<?php
/**
 * "Jobs that fit you" — real listings matched to the student's actual
 * profile (Chris, 2026-12-20). Guardrails (non-negotiable):
 *  - NEVER invent listings. Every job shown comes from a fetched public
 *    payload (Himalayas / MyJobMag / Arbeitnow / RemoteOK) and carries
 *    its real apply link, source and posted date.
 *  - Eligibility honesty (Phase 1, 2026-12-20): every listing carries an
 *    eligibility record parsed from the source's own location field.
 *    A role that states another country only is excluded entirely for a
 *    student it excludes — never shown as a fit or a stretch. Labels
 *    say "listing accepts Nigeria-based applicants" only when the
 *    source states the country; eligibility is never presented as
 *    work authorization. Remotive was retired in this phase (its API
 *    returned 14 jobs regardless of query; Himalayas replaces it).
 *  - Honest level fit: explicit senior roles are never presented as
 *    "fits" for a junior profile; they appear only in a clearly labelled
 *    stretch group, or not at all.
 *  - If nothing suitable is live, say so honestly instead of filling the
 *    gap with wrong-field roles.
 *  - Only the student's skills/level/field drive the search — name,
 *    email and phone never leave the server.
 * Results are cached server-side (6h) so translation stays fast and the
 * public APIs are hit politely.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_Jobs {

    private const CACHE_TTL = 21600; // 6 hours
    private const RECENCY_DAYS = 30;
    private const USER_AGENT = 'SkillzversityResumeBuilder/1.2 (+https://skillzversity.com)';
    private const MYJOBMAG_HOOK = 'svrb_myjobmag_poll';
    private const MYJOBMAG_FEED = 'https://www.myjobmag.com/aggregate_feed.xml';

    // ------------------------------------------------------------ fields

    /** Field key => [label, keywords, remote-search query]. */
    private static function fields(): array {
        return [
            'data' => ['Data & Analytics', ['data analyst','data analysis','data analytics','business intelligence','bi analyst','sql','power bi','powerbi','tableau','pivot tables','data cleaning','data reporting','reporting analyst','dashboards','kpi','statistics','pandas','data visualization','data visualisation','google analytics','analytics','machine learning','data scientist','data science','ml engineer','analytics engineer','bi developer','business analyst','data coordinator','data specialist','data associate','excel analyst','data entry','junior data'], 'data analyst'],
            'marketing' => ['Digital Marketing', ['digital marketing','seo','google ads','meta ads','facebook ads','social media','email marketing','content marketing','ppc','campaign','advertising','marketing','copywriting','copywriter','content writer','brand'], 'digital marketing'],
            'finance' => ['Finance & Accounting', ['accounting','accountant','financial','finance','bookkeeping','payroll','invoicing','budgeting','forecasting','audit','tax','accounts payable','accounts receivable','fraud','risk analyst','compliance'], 'financial analyst'],
            'hr' => ['Human Resources', ['human resources','hr analyst','recruitment','recruiting','talent acquisition','people operations','hris','onboarding','workforce'], 'human resources'],
            'project' => ['Project Management', ['project manager','project management','program manager','scrum','agile','project coordinator','delivery manager','pmp'], 'project manager'],
            'design' => ['Design', ['graphic design','graphic designer','photoshop','illustrator','coreldraw','figma','ui design','ux design','visual designer','branding','logo'], 'graphic designer'],
            'warehouse' => ['Warehouse & Logistics', ['warehouse','forklift','inventory','logistics','shipping','picking','packing','distribution','material handling','mhe','supply chain','stock','dispatch','lager','kommissionierer','versand','staplerfahrer','operations associate','lagerhelfer','lagerarbeiter','lagermitarbeiter','versandmitarbeiter','produktionshelfer','warehouse associate','warehouse worker','picker','packer','forklift driver','material handler','distribution associate','logistik'], 'warehouse logistics'],
            'support' => ['Customer Support', ['customer service','customer support','support specialist','call center','call centre','help desk','customer success','client support'], 'customer support'],
            'software' => ['Software Development', ['software developer','software engineer','web developer','javascript','typescript','react','php','java developer','full stack','full-stack','frontend','front-end','backend','back-end','programming','devsecops','devops','cloud','security engineer','software'], 'software developer'],
            'admin' => ['Administration', ['administrative','administration','office assistant','data entry','clerk','receptionist','office manager','virtual assistant','executive assistant'], 'administrative assistant'],
            'sales' => ['Sales', ['sales','business development','account executive','account manager','sales representative','lead generation'], 'sales'],
            'operations' => ['Operations', ['operations','operations manager','process improvement','quality control','quality assurance','production'], 'operations'],
        ];
    }

    private static function senior_terms(): array {
        return ['senior','sr.','sr ','principal','lead','director','head of','chief','staff','manager','architect','vp ','vice president'];
    }

    private static function junior_terms(): array {
        return ['junior','entry level','entry-level','intern','graduate','trainee','associate','apprentice','praktikum','werkstudent','assistant','helfer','aushilfe'];
    }

    // --------------------------------------------------------- profiling

    /** Years of experience evidenced in the structured resume/original. */
    private static function years_experience(array $resume, string $original): float {
        $years = 0.0;
        $hay = ($resume['summary'] ?? '') . "\n" . $original;
        if (preg_match_all('/(\d{1,2})\+?\s*(?:years?|yrs?)\b/i', $hay, $m)) {
            foreach ($m[1] as $n) {
                $years = max($years, (float) $n);
            }
        }
        $nowYear = (int) gmdate('Y');
        $intervals = [];
        foreach ((array) ($resume['experience'] ?? []) as $job) {
            $dates = (string) ($job['dates'] ?? '');
            if ($dates === '' || SVRB_AI::dates_invalid($dates)) {
                continue; // impossible dates prove no years
            }
            if (preg_match_all('/(19|20)\d{2}/', $dates, $mm)) {
                $ys = array_filter(array_map('intval', $mm[0]), static fn($y) => $y >= 1950 && $y <= $nowYear);
                if (empty($ys)) {
                    continue;
                }
                $start = min($ys);
                $end = preg_match('/present|current|now/i', $dates) ? $nowYear : max($ys);
                if ($end >= $start) {
                    $intervals[] = [$start, $end];
                }
            }
        }
        if (!empty($intervals)) {
            usort($intervals, static fn($a, $b) => $a[0] <=> $b[0]);
            $merged = [];
            foreach ($intervals as $iv) {
                $last = count($merged) - 1;
                if ($last >= 0 && $iv[0] <= $merged[$last][1]) {
                    $merged[$last][1] = max($merged[$last][1], $iv[1]);
                } else {
                    $merged[] = $iv;
                }
            }
            $spanYears = 0;
            foreach ($merged as $iv) {
                $spanYears += $iv[1] - $iv[0];
            }
            $years = max($years, (float) $spanYears);
        }
        return min($years, 40.0);
    }

    /** Seniority: 1 junior, 2 mid, 3 senior — from years + title signals. */
    private static function level_for(array $resume, string $original): array {
        $years = self::years_experience($resume, $original);
        $titles = strtolower(implode(' ', array_map(
            static fn($j) => (string) ($j['role'] ?? ''),
            (array) ($resume['experience'] ?? [])
        ))) . ' ' . strtolower((string) ($resume['headline'] ?? ''));
        $seniorTitle = false;
        foreach (self::senior_terms() as $t) {
            if (strpos($titles, $t) !== false) {
                $seniorTitle = true;
                break;
            }
        }
        $juniorTitle = false;
        foreach (self::junior_terms() as $t) {
            if (strpos($titles, $t) !== false) {
                $juniorTitle = true;
                break;
            }
        }
        // Senior needs senior evidence, not just elapsed years: an
        // "Assistant" with four years is mid-level, never senior.
        if ($seniorTitle && $years >= 4) {
            $level = 3;
        } elseif (!$seniorTitle && $years >= 7) {
            $level = 3;
        } elseif ($years >= 3 || ($seniorTitle && $years >= 2)) {
            $level = 2;
        } else {
            $level = 1;
        }
        $labels = [1 => 'junior', 2 => 'mid-level', 3 => 'senior'];
        return ['level' => $level, 'label' => $labels[$level], 'years' => $years];
    }

    /** Score fields against text; returns [fieldKey => score]. Fast substring match on normalized text (field detection only). */
    private static function field_scores(string $text): array {
        $hay = ' ' . SVRB_Scoring::normalize($text) . ' ';
        $scores = [];
        foreach (self::fields() as $key => $def) {
            $score = 0;
            foreach ($def[1] as $kw) {
                $k = SVRB_Scoring::normalize($kw);
                if ($k === '') {
                    continue;
                }
                if (strpos($hay, ' ' . $k . ' ') !== false || strpos($hay, ' ' . $k . 's ') !== false) {
                    $score += (strpos($k, ' ') !== false) ? 3 : 2;
                }
            }
            $scores[$key] = $score;
        }
        return $scores;
    }

    private static function best_field(array $scores): ?string {
        $best = null;
        $bestScore = 0;
        foreach ($scores as $key => $score) {
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $key;
            }
        }
        return $bestScore >= 2 ? $best : null;
    }

    /** Build the student profile from a stored translation. */
    public static function profile(array $resume, string $original): array {
        // Denied clauses never drive field or skill profiling: a shop
        // helper who says "never used SQL" is not a data profile.
        $positiveOriginal = SVRB_Scoring::positive_text($original);
        $text = SVRB_Scoring::resume_text($resume) . "\n" . $positiveOriginal;
        $scores = self::field_scores($text);
        $field = self::best_field($scores);
        $lvl = self::level_for($resume, $original);
        $skills = [];
        $seenSkill = [];
        foreach (array_map('strval', (array) ($resume['skills'] ?? [])) as $skill) {
            $skill = trim($skill);
            $key = str_replace(' ', '', SVRB_Scoring::normalize($skill));
            if ($skill === '' || $key === '' || isset($seenSkill[$key])) {
                continue;
            }
            // Only skills the original evidences (and does not deny)
            // count as proof for job matching. Edited-in keywords do not.
            if (SVRB_Scoring::negated_only($skill, $original)) {
                continue;
            }
            if (!SVRB_Scoring::matches_text($skill, $original)
                && !SVRB_Scoring::matches_text($skill, SVRB_Scoring::resume_text(['experience' => $resume['experience'] ?? []]))) {
                // Keep skills demonstrated by described duties even when
                // the exact term is absent; drop bare typed keywords.
                $dutyText = '';
                foreach ((array) ($resume['experience'] ?? []) as $job) {
                    $dutyText .= implode(' ', array_map('strval', (array) ($job['bullets'] ?? []))) . ' ';
                }
                if (!SVRB_Scoring::matches_text($skill, $dutyText)) {
                    continue;
                }
            }
            $seenSkill[$key] = true;
            $skills[] = $skill;
        }
        $top = [];
        foreach ($skills as $s) {
            $top[SVRB_Scoring::normalize($s)] = $s;
        }
        if ($field !== null) {
            $tokens = SVRB_Scoring::tokens($positiveOriginal . "\n" . implode(', ', $skills));
            foreach (self::fields()[$field][1] as $kw) {
                $n = SVRB_Scoring::normalize($kw);
                if (isset($top[$n])) {
                    continue;
                }
                // Skip keywords already covered by a listed skill
                // ("Excel" adds nothing next to "Microsoft Excel").
                $covered = false;
                foreach (array_keys($top) as $existing) {
                    if (str_replace(' ', '', $existing) === str_replace(' ', '', $n)
                        || strpos($existing, $n) !== false || strpos($n, $existing) !== false) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered && !SVRB_Scoring::negated_only($kw, $original) && SVRB_Scoring::matches_tokens($kw, $tokens)) {
                    $top[$n] = ucwords($kw);
                }
                if (count($top) >= 14) {
                    break;
                }
            }
        }
        $location = trim((string) ($resume['location'] ?? ''));
        $country = self::parse_country($location);
        return [
            'field' => $field,
            'fieldLabel' => $field !== null ? self::fields()[$field][0] : 'General',
            'level' => $lvl['level'],
            'levelLabel' => $lvl['label'],
            'years' => $lvl['years'],
            'skills' => array_values($top),
            'listedSkills' => $skills,
            'location' => $location,
            'country' => $country,
            'countryName' => $country !== null ? self::country_name($country) : null,
            'hasDegree' => (bool) preg_match('/\b(b\.?sc|bachelor|degree|diploma|university|college|master|phd|hnd|ond|bts|licence professionnelle)\b/i', $text),
        ];
    }

    /** Target level/field of a pasted JD (for the mismatch line). */
    private static function target_of(string $jobTitle, string $jd, array $keywords): array {
        $text = $jobTitle . "\n" . $jd . "\n" . implode(' ', array_map(static fn($k) => (string) ($k['term'] ?? ''), $keywords));
        $level = 2;
        $levelStated = false;
        // Seniority is read from the title, plus explicit senior phrases
        // in the body. "Present findings to managers" does not make a
        // plain Data Analyst posting senior.
        $titleLow = ' ' . strtolower($jobTitle) . ' ';
        foreach (self::senior_terms() as $t) {
            if (strpos($titleLow, $t) !== false) {
                $level = 3;
                $levelStated = true;
                break;
            }
        }
        if (!$levelStated && preg_match('/\b(senior|principal|head of|director|chief|vice president|vp)\b/i', $jd)) {
            $level = 3;
            $levelStated = true;
        }
        if (!$levelStated) {
            foreach (self::junior_terms() as $t) {
                if (strpos($titleLow, $t) !== false) {
                    $level = 1;
                    $levelStated = true;
                    break;
                }
            }
        }
        if (preg_match('/(\d{1,2})\+?\s*(?:years?|yrs?)\s+(?:of\s+)?(?:relevant\s+)?experience\b/i', $jd, $m)) {
            $req = (int) $m[1];
            if ($req >= 5) {
                $level = 3;
                $levelStated = true;
            } elseif ($req >= 3 && $level < 2) {
                $level = 2;
                $levelStated = true;
            }
        }
        $field = self::best_field(self::field_scores($text));
        $labels = [1 => 'junior', 2 => 'mid-level', 3 => 'senior'];
        return [
            'level' => $level,
            'levelLabel' => $labels[$level],
            'levelStated' => $levelStated,
            'field' => $field,
            'fieldLabel' => $field !== null ? self::fields()[$field][0] : null,
        ];
    }

    // ------------------------------------------------------------ fetching

    private static function get_json(string $url) {
        $resp = wp_remote_get($url, [
            'timeout' => 15,
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'],
        ]);
        if (is_wp_error($resp) || (int) wp_remote_retrieve_response_code($resp) !== 200) {
            return null;
        }
        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        return is_array($data) ? $data : null;
    }

    private static function strip_html(string $text): string {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/<[^>]+>/', ' ', $text)));
    }

    private static function date_str($value): string {
        if (is_numeric($value)) {
            return gmdate('Y-m-d', (int) $value);
        }
        $ts = strtotime((string) $value);
        return $ts ? gmdate('Y-m-d', $ts) : '';
    }

    // --------------------------------------------------------- eligibility

    /** Country name/alias (lowercase) => ISO code. Explicit statements only. */
    private static function country_dict(): array {
        return [
            'nigeria' => 'NG', 'canada' => 'CA', 'united states' => 'US', 'usa' => 'US', 'u.s.a.' => 'US', 'u.s.' => 'US', 'us' => 'US',
            'united kingdom' => 'GB', 'uk' => 'GB', 'u.k.' => 'GB', 'great britain' => 'GB', 'england' => 'GB', 'scotland' => 'GB', 'wales' => 'GB', 'northern ireland' => 'GB',
            'germany' => 'DE', 'deutschland' => 'DE', 'france' => 'FR', 'netherlands' => 'NL', 'holland' => 'NL', 'spain' => 'ES', 'italy' => 'IT',
            'switzerland' => 'CH', 'austria' => 'AT', 'poland' => 'PL', 'ireland' => 'IE', 'sweden' => 'SE', 'norway' => 'NO', 'denmark' => 'DK',
            'finland' => 'FI', 'portugal' => 'PT', 'belgium' => 'BE', 'luxembourg' => 'LU', 'malta' => 'MT', 'cyprus' => 'CY', 'iceland' => 'IS',
            'ukraine' => 'UA', 'romania' => 'RO', 'czech republic' => 'CZ', 'czechia' => 'CZ', 'hungary' => 'HU', 'greece' => 'GR', 'turkey' => 'TR', 'türkiye' => 'TR',
            'croatia' => 'HR', 'serbia' => 'RS', 'bulgaria' => 'BG', 'slovakia' => 'SK', 'slovenia' => 'SI', 'lithuania' => 'LT', 'latvia' => 'LV',
            'estonia' => 'EE', 'albania' => 'AL', 'montenegro' => 'ME', 'north macedonia' => 'MK', 'macedonia' => 'MK', 'bosnia and herzegovina' => 'BA', 'bosnia' => 'BA',
            'moldova' => 'MD', 'moldova, republic of' => 'MD', 'belarus' => 'BY', 'russia' => 'RU', 'russian federation' => 'RU',
            'australia' => 'AU', 'new zealand' => 'NZ', 'india' => 'IN', 'pakistan' => 'PK', 'bangladesh' => 'BD', 'sri lanka' => 'LK', 'nepal' => 'NP',
            'singapore' => 'SG', 'japan' => 'JP', 'china' => 'CN', 'hong kong' => 'HK', 'taiwan' => 'TW', 'south korea' => 'KR', 'korea' => 'KR', 'korea, republic of' => 'KR',
            'philippines' => 'PH', 'indonesia' => 'ID', 'vietnam' => 'VN', 'viet nam' => 'VN', 'thailand' => 'TH', 'malaysia' => 'MY',
            'myanmar' => 'MM', 'cambodia' => 'KH', 'laos' => 'LA', 'mongolia' => 'MN', 'kazakhstan' => 'KZ', 'uzbekistan' => 'UZ',
            'georgia' => 'GE', 'armenia' => 'AM', 'azerbaijan' => 'AZ', 'afghanistan' => 'AF', 'iran' => 'IR', 'iraq' => 'IQ',
            'south africa' => 'ZA', 'kenya' => 'KE', 'ghana' => 'GH', 'egypt' => 'EG', 'morocco' => 'MA', 'algeria' => 'DZ', 'tunisia' => 'TN',
            'libya' => 'LY', 'sudan' => 'SD', 'ethiopia' => 'ET', 'uganda' => 'UG', 'tanzania' => 'TZ', 'tanzania, united republic of' => 'TZ',
            'rwanda' => 'RW', 'senegal' => 'SN', 'cameroon' => 'CM', 'ivory coast' => 'CI', "côte d'ivoire" => 'CI', 'angola' => 'AO',
            'zambia' => 'ZM', 'zimbabwe' => 'ZW', 'botswana' => 'BW', 'namibia' => 'NA', 'mozambique' => 'MZ', 'madagascar' => 'MG',
            'mali' => 'ML', 'burkina faso' => 'BF', 'niger' => 'NE', 'benin' => 'BJ', 'togo' => 'TG', 'sierra leone' => 'SL', 'liberia' => 'LR',
            'guinea' => 'GN', 'gabon' => 'GA', 'congo' => 'CG', 'congo, the democratic republic of the' => 'CD', 'democratic republic of the congo' => 'CD',
            'mauritius' => 'MU', 'seychelles' => 'SC', 'cape verde' => 'CV', 'cabo verde' => 'CV', 'eswatini' => 'SZ', 'swaziland' => 'SZ',
            'brazil' => 'BR', 'mexico' => 'MX', 'argentina' => 'AR', 'chile' => 'CL', 'colombia' => 'CO', 'peru' => 'PE', 'venezuela' => 'VE',
            'bolivia' => 'BO', 'ecuador' => 'EC', 'uruguay' => 'UY', 'paraguay' => 'PY', 'guatemala' => 'GT', 'costa rica' => 'CR', 'panama' => 'PA',
            'dominican republic' => 'DO', 'cuba' => 'CU', 'jamaica' => 'JM', 'trinidad and tobago' => 'TT',
            'united arab emirates' => 'AE', 'uae' => 'AE', 'saudi arabia' => 'SA', 'qatar' => 'QA', 'kuwait' => 'KW', 'bahrain' => 'BH',
            'oman' => 'OM', 'jordan' => 'JO', 'lebanon' => 'LB', 'israel' => 'IL', 'palestine, state of' => 'PS', 'palestine' => 'PS',
            'syrian arab republic' => 'SY', 'syria' => 'SY', 'yemen' => 'YE', 'brunei' => 'BN', 'timor-leste' => 'TL',
        ];
    }

    private static function country_name(string $iso): string {
        static $names = null;
        if ($names === null) {
            $names = [
                'NG' => 'Nigeria', 'CA' => 'Canada', 'US' => 'United States', 'GB' => 'United Kingdom', 'DE' => 'Germany', 'FR' => 'France',
                'NL' => 'Netherlands', 'ES' => 'Spain', 'IT' => 'Italy', 'CH' => 'Switzerland', 'AT' => 'Austria', 'PL' => 'Poland',
                'IE' => 'Ireland', 'SE' => 'Sweden', 'NO' => 'Norway', 'DK' => 'Denmark', 'FI' => 'Finland', 'PT' => 'Portugal',
                'BE' => 'Belgium', 'AU' => 'Australia', 'IN' => 'India', 'ZA' => 'South Africa', 'KE' => 'Kenya', 'GH' => 'Ghana',
                'EG' => 'Egypt', 'MA' => 'Morocco', 'BR' => 'Brazil', 'MX' => 'Mexico', 'AR' => 'Argentina', 'JP' => 'Japan',
                'SG' => 'Singapore', 'AE' => 'United Arab Emirates', 'IL' => 'Israel', 'NZ' => 'New Zealand', 'PH' => 'Philippines',
                'ID' => 'Indonesia', 'VN' => 'Vietnam', 'TH' => 'Thailand', 'MY' => 'Malaysia', 'PK' => 'Pakistan', 'BD' => 'Bangladesh',
                'UA' => 'Ukraine', 'RO' => 'Romania', 'CZ' => 'Czechia', 'HU' => 'Hungary', 'GR' => 'Greece', 'TR' => 'Turkey',
                'SA' => 'Saudi Arabia', 'QA' => 'Qatar', 'KW' => 'Kuwait', 'CL' => 'Chile', 'CO' => 'Colombia', 'PE' => 'Peru',
                'KR' => 'South Korea', 'CN' => 'China', 'HK' => 'Hong Kong', 'TW' => 'Taiwan', 'RU' => 'Russia',
                'ET' => 'Ethiopia', 'UG' => 'Uganda', 'TZ' => 'Tanzania', 'RW' => 'Rwanda', 'SN' => 'Senegal', 'CM' => 'Cameroon',
                'CI' => "Côte d'Ivoire", 'AO' => 'Angola', 'ZM' => 'Zambia', 'ZW' => 'Zimbabwe',
            ];
        }
        return $names[$iso] ?? $iso;
    }

    /** City / province / state (lowercase) => ISO. NG + CA exhaustive-ish; world majors for symmetric exclusion. */
    private static function place_dict(): array {
        return [
            // Nigeria
            'lagos' => 'NG', 'abuja' => 'NG', 'fct' => 'NG', 'port harcourt' => 'NG', 'ibadan' => 'NG', 'kano' => 'NG', 'kaduna' => 'NG',
            'enugu' => 'NG', 'benin city' => 'NG', 'onitsha' => 'NG', 'aba' => 'NG', 'jos' => 'NG', 'ilorin' => 'NG', 'abeokuta' => 'NG',
            'warri' => 'NG', 'uyo' => 'NG', 'calabar' => 'NG', 'akure' => 'NG', 'owerri' => 'NG', 'awka' => 'NG', 'asaba' => 'NG',
            'maiduguri' => 'NG', 'sokoto' => 'NG', 'zaria' => 'NG', 'osogbo' => 'NG', 'ado ekiti' => 'NG', 'ekiti' => 'NG', 'ogun' => 'NG',
            'oyo' => 'NG', 'osun' => 'NG', 'ondo' => 'NG', 'anambra' => 'NG', 'imo' => 'NG', 'delta' => 'NG', 'rivers' => 'NG',
            'akwa ibom' => 'NG', 'cross river' => 'NG', 'plateau' => 'NG', 'kwara' => 'NG', 'kogi' => 'NG', 'niger state' => 'NG',
            'edo' => 'NG', 'ebonyi' => 'NG', 'abia' => 'NG', 'bayelsa' => 'NG', 'taraba' => 'NG', 'adamawa' => 'NG', 'bauchi' => 'NG',
            'gombe' => 'NG', 'borno' => 'NG', 'yobe' => 'NG', 'jigawa' => 'NG', 'kebbi' => 'NG', 'zamfara' => 'NG', 'katsina' => 'NG',
            'nasarawa' => 'NG', 'benue' => 'NG', 'lekki' => 'NG', 'ikeja' => 'NG', 'ajah' => 'NG', 'surulere' => 'NG', 'yaba' => 'NG',
            // Canada
            'toronto' => 'CA', 'vancouver' => 'CA', 'montreal' => 'CA', 'montréal' => 'CA', 'calgary' => 'CA', 'ottawa' => 'CA',
            'edmonton' => 'CA', 'winnipeg' => 'CA', 'quebec city' => 'CA', 'québec' => 'CA', 'quebec' => 'CA', 'hamilton' => 'CA',
            'kitchener' => 'CA', 'waterloo' => 'CA', 'victoria' => 'CA', 'halifax' => 'CA', 'mississauga' => 'CA', 'brampton' => 'CA',
            'etobicoke' => 'CA', 'scarborough' => 'CA', 'north york' => 'CA', 'surrey' => 'CA', 'laval' => 'CA', 'gatineau' => 'CA',
            'ontario' => 'CA', 'british columbia' => 'CA', 'alberta' => 'CA', 'manitoba' => 'CA', 'saskatchewan' => 'CA',
            'nova scotia' => 'CA', 'new brunswick' => 'CA', 'newfoundland' => 'CA', 'prince edward island' => 'CA',
            'on' => 'CA', 'bc' => 'CA', 'ab' => 'CA', 'qc' => 'CA', 'mb' => 'CA', 'sk' => 'CA', 'ns' => 'CA', 'nb' => 'CA', 'nl' => 'CA',
            // World majors (place-bound detection)
            'london' => 'GB', 'manchester' => 'GB', 'birmingham' => 'GB', 'leeds' => 'GB', 'glasgow' => 'GB', 'edinburgh' => 'GB', 'bristol' => 'GB', 'cardiff' => 'GB', 'belfast' => 'GB',
            'berlin' => 'DE', 'munich' => 'DE', 'münchen' => 'DE', 'hamburg' => 'DE', 'frankfurt' => 'DE', 'cologne' => 'DE', 'köln' => 'DE', 'stuttgart' => 'DE', 'düsseldorf' => 'DE', 'dusseldorf' => 'DE', 'leipzig' => 'DE', 'dresden' => 'DE', 'hannover' => 'DE', 'nuremberg' => 'DE', 'bremen' => 'DE',
            'paris' => 'FR', 'lyon' => 'FR', 'marseille' => 'FR', 'toulouse' => 'FR', 'nantes' => 'FR', 'lille' => 'FR', 'bordeaux' => 'FR',
            'amsterdam' => 'NL', 'rotterdam' => 'NL', 'utrecht' => 'NL', 'eindhoven' => 'NL', 'the hague' => 'NL',
            'madrid' => 'ES', 'barcelona' => 'ES', 'valencia' => 'ES', 'seville' => 'ES', 'malaga' => 'ES', 'málaga' => 'ES',
            'milan' => 'IT', 'rome' => 'IT', 'turin' => 'IT', 'naples' => 'IT', 'bologna' => 'IT',
            'zurich' => 'CH', 'zürich' => 'CH', 'geneva' => 'CH', 'basel' => 'CH', 'bern' => 'CH', 'lausanne' => 'CH',
            'vienna' => 'AT', 'salzburg' => 'AT', 'graz' => 'AT', 'innsbruck' => 'AT',
            'warsaw' => 'PL', 'krakow' => 'PL', 'kraków' => 'PL', 'wroclaw' => 'PL', 'wrocław' => 'PL', 'poznan' => 'PL', 'gdansk' => 'PL',
            'dublin' => 'IE', 'cork' => 'IE', 'galway' => 'IE',
            'stockholm' => 'SE', 'gothenburg' => 'SE', 'oslo' => 'NO', 'bergen' => 'NO', 'copenhagen' => 'DK', 'aarhus' => 'DK', 'helsinki' => 'FI',
            'lisbon' => 'PT', 'porto' => 'PT', 'brussels' => 'BE', 'antwerp' => 'BE', 'ghent' => 'BE',
            'new york' => 'US', 'san francisco' => 'US', 'los angeles' => 'US', 'chicago' => 'US', 'austin' => 'US', 'seattle' => 'US',
            'boston' => 'US', 'denver' => 'US', 'atlanta' => 'US', 'dallas' => 'US', 'houston' => 'US', 'miami' => 'US', 'portland' => 'US',
            'san diego' => 'US', 'phoenix' => 'US', 'nashville' => 'US', 'charlotte' => 'US', 'minneapolis' => 'US', 'detroit' => 'US',
            'sydney' => 'AU', 'melbourne' => 'AU', 'brisbane' => 'AU', 'perth' => 'AU', 'adelaide' => 'AU', 'canberra' => 'AU',
            'auckland' => 'NZ', 'wellington' => 'NZ',
            'bangalore' => 'IN', 'bengaluru' => 'IN', 'mumbai' => 'IN', 'delhi' => 'IN', 'new delhi' => 'IN', 'hyderabad' => 'IN', 'pune' => 'IN', 'chennai' => 'IN', 'kolkata' => 'IN',
            'singapore' => 'SG', 'tokyo' => 'JP', 'seoul' => 'KR', 'shanghai' => 'CN', 'beijing' => 'CN', 'shenzhen' => 'CN',
            'dubai' => 'AE', 'abu dhabi' => 'AE', 'tel aviv' => 'IL', 'jerusalem' => 'IL', 'riyadh' => 'SA', 'doha' => 'QA',
            'cape town' => 'ZA', 'johannesburg' => 'ZA', 'durban' => 'ZA', 'pretoria' => 'ZA', 'nairobi' => 'KE', 'accra' => 'GH',
            'cairo' => 'EG', 'casablanca' => 'MA', 'addis ababa' => 'ET', 'kampala' => 'UG', 'dar es salaam' => 'TZ', 'kigali' => 'RW', 'dakar' => 'SN',
            'são paulo' => 'BR', 'sao paulo' => 'BR', 'rio de janeiro' => 'BR', 'mexico city' => 'MX', 'buenos aires' => 'AR',
            'santiago' => 'CL', 'bogotá' => 'CO', 'bogota' => 'CO', 'lima' => 'PE',
            'kyiv' => 'UA', 'kiev' => 'UA', 'bucharest' => 'RO', 'prague' => 'CZ', 'budapest' => 'HU', 'athens' => 'GR', 'istanbul' => 'TR',
            'zagreb' => 'HR', 'belgrade' => 'RS', 'sofia' => 'BG', 'bratislava' => 'SK', 'ljubljana' => 'SI', 'vilnius' => 'LT', 'riga' => 'LV', 'tallinn' => 'EE',
            'luxembourg' => 'LU', 'valletta' => 'MT', 'nicosia' => 'CY', 'reykjavik' => 'IS', 'reykjavík' => 'IS',
            'karachi' => 'PK', 'lahore' => 'PK', 'islamabad' => 'PK', 'dhaka' => 'BD', 'colombo' => 'LK', 'kathmandu' => 'NP',
            'manila' => 'PH', 'jakarta' => 'ID', 'ho chi minh' => 'VN', 'hanoi' => 'VN', 'bangkok' => 'TH', 'kuala lumpur' => 'MY',
            'moscow' => 'RU', 'minsk' => 'BY', 'tbilisi' => 'GE', 'yerevan' => 'AM', 'baku' => 'AZ', 'almaty' => 'KZ',
        ];
    }

    /** Region label => ISO codes it credibly contains (for the region tier only; never creates an "eligible" claim). */
    private static function region_countries(string $region): array {
        $europe = ['GB','DE','FR','NL','ES','IT','CH','AT','PL','IE','SE','NO','DK','FI','PT','BE','LU','MT','CY','IS','UA','RO','CZ','HU','GR','HR','RS','BG','SK','SI','LT','LV','EE','AL','ME','MK','BA','MD','BY','RU'];
        $africa = ['NG','GH','KE','ZA','EG','MA','ET','UG','TZ','RW','SN','CM','CI','AO','ZM','ZW','BW','NA','MZ','DZ','TN','LY','SD','ML','BF','NE','BJ','TG','SL','LR','GN','GA','CG','CD','MU','SC','MG','CV','SZ'];
        $middleEast = ['AE','IL','SA','QA','KW','BH','OM','JO','LB','IQ','IR','EG','TR','PS','SY','YE'];
        $asia = ['IN','SG','JP','CN','HK','TW','KR','PH','ID','VN','TH','MY','PK','BD','LK','NP','MM','KH','LA','MN','KZ','UZ','GE','AM','AZ','AF','BN','TL'];
        switch (strtolower($region)) {
            case 'emea': return array_values(array_unique(array_merge($europe, $africa, $middleEast)));
            case 'europe': return $europe;
            case 'africa': return $africa;
            case 'middle east': return $middleEast;
            case 'north america': return ['CA','US','MX'];
            case 'americas': return ['CA','US','MX','BR','AR','CL','CO','PE','VE','BO','EC','UY','PY','GT','CR','PA','DO','CU','JM','TT'];
            case 'south america': return ['BR','AR','CL','CO','PE','VE','BO','EC','UY','PY'];
            case 'latam': case 'latin america': return ['MX','BR','AR','CL','CO','PE','VE','BO','EC','UY','PY','GT','CR','PA','DO','CU','JM','TT'];
            case 'asia': return $asia;
            case 'apac': return array_merge($asia, ['AU','NZ']);
            case 'oceania': return ['AU','NZ'];
            default: return [];
        }
    }

    private static function region_names(): array {
        return [
            'emea' => 'EMEA', 'europe' => 'Europe', 'africa' => 'Africa', 'middle east' => 'Middle East',
            'north america' => 'North America', 'south america' => 'South America', 'americas' => 'the Americas',
            'latin america' => 'Latin America', 'latam' => 'LATAM', 'asia' => 'Asia', 'apac' => 'APAC', 'oceania' => 'Oceania',
        ];
    }

    /** Match a country in a token: exact dictionary hit, else word-boundary name inside the token (longest names first). */
    private static function match_country(string $token): ?string {
        $t = trim(strtolower($token));
        if ($t === '') {
            return null;
        }
        $dict = self::country_dict();
        if (isset($dict[$t])) {
            return $dict[$t];
        }
        $names = array_keys($dict);
        usort($names, static fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($names as $name) {
            if (strlen($name) <= 2) {
                continue; // 'us'/'uk' only count as exact tokens
            }
            if (preg_match('/\b' . preg_quote($name, '/') . '\b/u', $t)) {
                return $dict[$name];
            }
        }
        return null;
    }

    /** Student country from free-text location. Country name first, then demonym, then city/province/state. Null = unknown (neutral). */
    private static function parse_country(string $text): ?string {
        $t = ' ' . strtolower(trim($text)) . ' ';
        if (trim($t) === '') {
            return null;
        }
        $iso = self::match_country($text);
        if ($iso !== null) {
            return $iso;
        }
        $demonyms = ['nigerian' => 'NG', 'canadian' => 'CA', 'american' => 'US', 'british' => 'GB', 'german' => 'DE', 'french' => 'FR', 'ghanaian' => 'GH', 'kenyan' => 'KE', 'south african' => 'ZA'];
        foreach ($demonyms as $d => $code) {
            if (preg_match('/\b' . preg_quote($d, '/') . '\b/u', $t)) {
                return $code;
            }
        }
        foreach (self::place_dict() as $place => $code) {
            if (strlen($place) <= 2) {
                continue; // province codes need comma context; city names carry the signal
            }
            if (preg_match('/\b' . preg_quote($place, '/') . '\b/u', $t)) {
                return $code;
            }
        }
        if (preg_match('/,\s*(on|bc|ab|qc|mb|sk|ns|nb|nl|pei)\b/i', $text)) {
            return 'CA';
        }
        return null;
    }

    private static function elig_base(string $source, string $evidence): array {
        return [
            'scope' => 'unknown', 'countries' => [], 'regions' => [], 'place' => null,
            'placeCountry' => null, 'remote' => false, 'evidence' => $source . ' ' . $evidence, 'tzNote' => null,
        ];
    }

    /**
     * Parse eligibility from a source location string (Arbeitnow / RemoteOK).
     * Eligible only on explicit statement in the location field; title/tags
     * never create eligibility. Description prose may only downgrade
     * (hidden restrictions) or, via strict phrases, confirm worldwide.
     */
    private static function parse_eligibility(string $location, string $source, string $title = '', string $desc = ''): array {
        $loc = trim($location);
        $elig = self::elig_base($source, 'location: "' . $loc . '"');
        $low = strtolower($loc);
        $elig['remote'] = (strpos($low, 'remote') !== false) || $source === 'RemoteOK';
        if (preg_match('/([a-z][a-z ]*?time ?zones?)/i', $loc, $tm)) {
            $elig['tzNote'] = trim($tm[1]);
        }
        if ($loc === '' || $low === 'see listing') {
            return self::elig_desc_scan($elig, $title, $desc);
        }
        // "X Only" — the most trustworthy signal in any payload.
        if (preg_match('/^(.+?)\s+only$/i', $loc, $om)) {
            $iso = self::match_country($om[1]);
            if ($iso !== null) {
                $elig['scope'] = 'countries';
                $elig['countries'] = [$iso];
                $elig['remote'] = true;
                return $elig;
            }
        }
        if (preg_match('/\b(worldwide|anywhere in the world|anywhere|global)\b/i', $loc)) {
            $elig['scope'] = 'worldwide';
            $elig['remote'] = true;
            return $elig;
        }
        // Tokenize: "Remote (United States | United Kingdom | Canada)", "Berlin, Germany", "EMEA - U.K.".
        $work = str_replace(['(', ')'], ',', $loc);
        $tokens = preg_split('/[,|\/;]+/', $work) ?: [];
        $skip = ['remote', 'hybrid', 'onsite', 'on-site', 'on site', 'full-time', 'full time', 'part-time', 'part time', 'contract', 'see listing', ''];
        $placeCandidate = null;
        foreach ($tokens as $rawToken) {
            $token = trim($rawToken);
            $tl = strtolower($token);
            if (in_array($tl, $skip, true) || strpos($tl, 'timezone') !== false || strpos($tl, 'time zone') !== false) {
                continue;
            }
            // Region-qualified forms: "EMEA - U.K." — the qualifier wins.
            $parts = preg_split('/\s+-\s+/', $token) ?: [$token];
            foreach ($parts as $part) {
                $pl = strtolower(trim($part));
                if ($pl === '' || in_array($pl, $skip, true)) {
                    continue;
                }
                if ($pl === 'dach') {
                    $elig['countries'] = array_values(array_unique(array_merge($elig['countries'], ['DE', 'AT', 'CH'])));
                    continue;
                }
                if ($pl === 'nordics') {
                    $elig['countries'] = array_values(array_unique(array_merge($elig['countries'], ['SE', 'NO', 'DK', 'FI', 'IS'])));
                    continue;
                }
                if ($pl === 'benelux') {
                    $elig['countries'] = array_values(array_unique(array_merge($elig['countries'], ['BE', 'NL', 'LU'])));
                    continue;
                }
                if ($pl === 'eu' || $pl === 'european union') {
                    $elig['countries'] = array_values(array_unique(array_merge($elig['countries'], ['DE','FR','NL','ES','IT','AT','PL','IE','SE','DK','FI','PT','BE','LU','MT','CY','UA','RO','CZ','HU','GR','HR','BG','SK','SI','LT','LV','EE'])));
                    continue;
                }
                $regions = self::region_names();
                if (isset($regions[$pl])) {
                    $elig['regions'][] = $regions[$pl];
                    continue;
                }
                $iso = self::match_country($part);
                if ($iso !== null) {
                    $elig['countries'][] = $iso;
                    continue;
                }
                $places = self::place_dict();
                if (isset($places[$pl])) {
                    $elig['countries'][] = $places[$pl];
                    if ($elig['place'] === null) {
                        $elig['place'] = trim($part);
                        $elig['placeCountry'] = $places[$pl];
                    }
                    continue;
                }
                if ($placeCandidate === null && preg_match('/^[a-zà-ÿ\'’ .-]+$/iu', $part)) {
                    $placeCandidate = trim($part);
                }
            }
        }
        $elig['countries'] = array_values(array_unique($elig['countries']));
        $elig['regions'] = array_values(array_unique($elig['regions']));
        if (count($elig['countries']) >= 2) {
            $elig['remote'] = true; // a country list describes where remote applicants may be based
        }
        if (!empty($elig['countries'])) {
            $elig['scope'] = 'countries';
            if ($elig['place'] === null && $placeCandidate !== null && count($tokens) <= 3 && !$elig['remote']) {
                $elig['place'] = $placeCandidate;
                $elig['placeCountry'] = $elig['countries'][0];
            }
            return $elig;
        }
        if (!empty($elig['regions'])) {
            $elig['scope'] = 'region';
            return self::elig_desc_scan($elig, $title, $desc);
        }
        if ($placeCandidate !== null) {
            $elig['place'] = $placeCandidate; // place-bound, country unresolved
        }
        return self::elig_desc_scan($elig, $title, $desc);
    }

    /** Description/title scan: downgrade on hidden restrictions; strict phrases may confirm worldwide. Never creates a country claim from prose alone without a restriction statement. */
    private static function elig_desc_scan(array $elig, string $title, string $desc): array {
        $hay = $title . "\n" . $desc;
        if (preg_match('/\bDACH\b/', $hay)) {
            $elig['scope'] = 'countries';
            $elig['countries'] = ['DE', 'AT', 'CH'];
            $elig['evidence'] .= '; title/description states DACH';
            return $elig;
        }
        if (preg_match('/\((m\/w\/d|m\/f\/d|d\/m\/w|w\/m\/d)\)/i', $title) && $elig['scope'] === 'unknown') {
            $elig['scope'] = 'countries';
            $elig['countries'] = ['DE', 'AT', 'CH'];
            $elig['evidence'] .= '; German-market title marker';
            return $elig;
        }
        $restrictionPatterns = [
            '/must be (?:based|located|residing) in ([a-z][a-z ]{2,30})/i',
            '/must reside in ([a-z][a-z ]{2,30})/i',
            '/only (?:accepting )?applicants (?:in|from) ([a-z][a-z ]{2,30})/i',
            '/eligible to work in (?:the )?([a-z][a-z. ]{1,25})/i',
            '/\b(us|u\.s\.|usa|uk|u\.k\.|canada|nigeria|germany|united states|united kingdom)[ -]only\b/i',
        ];
        foreach ($restrictionPatterns as $pattern) {
            if (preg_match($pattern, $hay, $m)) {
                $iso = self::match_country(trim((string) preg_replace('/\b(only|applicants|residents|candidates)\b/i', '', $m[1])));
                if ($iso !== null) {
                    $elig['scope'] = 'countries';
                    $elig['countries'] = [$iso];
                    $elig['evidence'] .= '; restriction stated in listing text';
                    return $elig;
                }
            }
        }
        if ($elig['scope'] === 'unknown') {
            foreach (['from anywhere in the world', 'work from anywhere', 'wherever in the world', 'anywhere in the world', 'fully remote worldwide', 'remote worldwide'] as $phrase) {
                if (stripos($hay, $phrase) !== false) {
                    $elig['scope'] = 'worldwide';
                    $elig['remote'] = true;
                    $elig['evidence'] .= '; listing text states "' . $phrase . '"';
                    return $elig;
                }
            }
        }
        return $elig;
    }

    /**
     * Verdict for one job vs the student's country.
     * @return array{exclude:bool, boost:int, label:string}
     */
    private static function eligibility_verdict(array $elig, ?string $student): array {
        $scope = (string) ($elig['scope'] ?? 'unknown');
        $countries = (array) ($elig['countries'] ?? []);
        $regions = (array) ($elig['regions'] ?? []);
        $place = $elig['place'] ?? null;
        $placeCountry = $elig['placeCountry'] ?? null;
        $remote = !empty($elig['remote']);
        $tz = !empty($elig['tzNote']) ? ' · ' . $elig['tzNote'] : '';
        $names = static function (array $isos): string {
            $out = array_map(static fn($i) => self::country_name((string) $i), $isos);
            if (count($out) > 3) {
                return implode(', ', array_slice($out, 0, 3)) . ' +' . (count($out) - 3) . ' more';
            }
            return implode(', ', $out);
        };
        if ($student === null) {
            if ($scope === 'worldwide') {
                $label = 'Remote — listing states worldwide';
            } elseif ($scope === 'countries') {
                if ($place !== null && !$remote) {
                    $label = 'Based in ' . $place . ($placeCountry !== null && stripos((string) $place, self::country_name((string) $placeCountry)) === false ? ', ' . self::country_name((string) $placeCountry) : '');
                } else {
                    $label = 'Remote — accepts applicants in ' . $names($countries);
                }
            } elseif ($scope === 'region') {
                $label = 'Remote — listing states ' . implode(', ', $regions) . '; check eligibility';
            } elseif ($place !== null) {
                $label = 'Based in ' . $place . ' — check eligibility';
            } elseif ($remote) {
                $label = 'Remote — check eligibility on the listing';
            } else {
                $label = 'Location not stated — check the listing';
            }
            return ['exclude' => false, 'boost' => 0, 'label' => $label . $tz];
        }
        $studentName = self::country_name($student);
        if ($scope === 'worldwide') {
            return ['exclude' => false, 'boost' => 6, 'label' => 'Remote — listing states worldwide' . $tz];
        }
        if ($scope === 'countries') {
            if (!in_array($student, $countries, true)) {
                return ['exclude' => true, 'boost' => 0, 'label' => ''];
            }
            $label = $remote
                ? 'Remote — listing accepts ' . $studentName . '-based applicants'
                : $studentName . '-based role';
            return ['exclude' => false, 'boost' => 12, 'label' => $label . $tz];
        }
        if ($scope === 'region') {
            foreach ($regions as $region) {
                if (in_array($student, self::region_countries((string) $region), true)) {
                    return ['exclude' => false, 'boost' => 4, 'label' => 'Remote — listing states ' . $region . '; check eligibility' . $tz];
                }
            }
            return ['exclude' => true, 'boost' => 0, 'label' => ''];
        }
        // unknown
        if ($place !== null) {
            // Place-bound elsewhere (or unresolved): a dead end for this student.
            if ($placeCountry === $student) {
                return ['exclude' => false, 'boost' => 12, 'label' => $studentName . '-based role' . $tz];
            }
            return ['exclude' => true, 'boost' => 0, 'label' => ''];
        }
        return ['exclude' => false, 'boost' => 0, 'label' => ($remote ? 'Remote — check eligibility on the listing' : 'Location not stated — check the listing') . $tz];
    }

    /** Quality blocklist: adult listings and language/region-locked roles that slip into "worldwide". Nigerian-language roles stay when Nigeria-eligible. */
    private static function blocked_job(string $title, string $desc, array $elig): bool {
        $hay = $title . "\n" . mb_substr($desc, 0, 1500);
        if (preg_match('/\b(18\+|adult|onlyfans|erotic|nsfw|fan chat|creator subscription|adult rtb)\b/i', $hay)) {
            return true;
        }
        if (preg_match('/\(latam\)|latam only|apac only|\(apac\)|emea only|\(emea\)/i', $title)) {
            return true;
        }
        if (preg_match('/\b(dutch|polish|portuguese|german|spanish|french|italian|korean|japanese|mandarin|arabic|turkish|romanian|czech|hungarian|ukrainian|russian|hindi|thai|vietnamese|indonesian|malay|tagalog|swedish|norwegian|danish|finnish|greek|hebrew|persian|urdu|bengali|tamil|telugu|swahili|amharic)[ -]?(speaking|speaker|language|native|fluent|bilingual)\b/i', $hay)) {
            return true;
        }
        // Language-expert titles ("Bilingual Analyst - Bengali Expert",
        // "Punjabi Expert"): the language IS the job requirement.
        if (preg_match('/\b(bengali|punjabi|marathi|gujarati|kannada|malayalam|odia|assamese|hindi|urdu|tamil|telugu|dutch|polish|portuguese|korean|japanese|mandarin|arabic|turkish|romanian|czech|hungarian|ukrainian|russian|thai|vietnamese|tagalog|swedish|norwegian|danish|finnish|greek|hebrew|persian|swahili|amharic|german|spanish|french|italian)\b/i', $title)
            && preg_match('/\b(bilingual|expert|specialist|native|fluent|speaker|speaking|language|trainer|rater|annotator)\b/i', $title)) {
            return true;
        }
        if (preg_match('/\b(hausa|yoruba|igbo|pidgin)[ -]?(speaking|speaker|language|native|fluent|bilingual)\b/i', $hay)) {
            $countries = (array) ($elig['countries'] ?? []);
            return !in_array('NG', $countries, true) && ($elig['scope'] ?? '') !== 'worldwide';
        }
        return false;
    }

    private static function normalize_arbeitnow(array $payload): array {
        $out = [];
        foreach ((array) ($payload['data'] ?? []) as $j) {
            if (!is_array($j)) {
                continue;
            }
            $location = trim((string) ($j['location'] ?? ''));
            if (!empty($j['remote'])) {
                $location = 'Remote' . ($location !== '' ? ' (' . $location . ')' : '');
            }
            $title = trim((string) ($j['title'] ?? ''));
            $desc = mb_substr(self::strip_html((string) ($j['description'] ?? '')), 0, 3000);
            $locDisplay = $location !== '' ? $location : 'See listing';
            $out[] = [
                'title' => $title,
                'company' => trim((string) ($j['company_name'] ?? '')),
                'location' => $locDisplay,
                'url' => trim((string) ($j['url'] ?? '')),
                'datePosted' => self::date_str($j['created_at'] ?? ''),
                'source' => 'Arbeitnow',
                'jobType' => implode(', ', array_map('strval', (array) ($j['job_types'] ?? []))),
                'tags' => array_map('strval', (array) ($j['tags'] ?? [])),
                'eligibility' => self::parse_eligibility($locDisplay, 'Arbeitnow', $title, $desc),
                '_levelHint' => null,
                '_desc' => $desc,
            ];
        }
        return $out;
    }

    private static function normalize_remoteok(array $payload): array {
        $out = [];
        foreach ($payload as $j) {
            if (!is_array($j) || empty($j['position'])) {
                continue; // first element is RemoteOK's legal notice
            }
            $title = trim((string) $j['position']);
            $desc = mb_substr(self::strip_html((string) ($j['description'] ?? '')), 0, 3000);
            $locDisplay = trim((string) ($j['location'] ?? 'Remote')) ?: 'Remote';
            $out[] = [
                'title' => $title,
                'company' => trim((string) ($j['company'] ?? '')),
                'location' => $locDisplay,
                'url' => trim((string) ($j['url'] ?? ($j['apply_url'] ?? ''))),
                'datePosted' => self::date_str($j['date'] ?? ($j['epoch'] ?? '')),
                'source' => 'RemoteOK',
                'jobType' => '',
                'tags' => array_map('strval', (array) ($j['tags'] ?? [])),
                'eligibility' => self::parse_eligibility($locDisplay, 'RemoteOK', $title, $desc),
                '_levelHint' => null,
                '_desc' => $desc,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------- Himalayas

    /** Himalayas seniority[] => level hint (lowest stated level wins: a role open to entry-level is a junior fit). */
    private static function himalayas_level(array $seniority): ?int {
        $map = ['internship' => 1, 'entry-level' => 1, 'entry level' => 1, 'mid-level' => 2, 'mid level' => 2, 'senior' => 3, 'manager' => 3, 'director' => 3, 'executive' => 3, 'lead' => 3];
        $levels = [];
        foreach ($seniority as $s) {
            $k = strtolower(trim((string) $s));
            if (isset($map[$k])) {
                $levels[] = $map[$k];
            }
        }
        return empty($levels) ? null : min($levels);
    }

    private static function normalize_himalayas(array $payload): array {
        $out = [];
        foreach ((array) ($payload['jobs'] ?? []) as $j) {
            if (!is_array($j)) {
                continue;
            }
            $expiry = (int) ($j['expiryDate'] ?? 0);
            if ($expiry > 0 && $expiry < time()) {
                continue; // Himalayas terms: remove expired jobs
            }
            $restrictions = array_values(array_filter(array_map('strval', (array) ($j['locationRestrictions'] ?? []))));
            $countries = [];
            foreach ($restrictions as $name) {
                $iso = self::match_country($name);
                if ($iso !== null) {
                    $countries[] = $iso;
                }
            }
            $countries = array_values(array_unique($countries));
            $elig = self::elig_base('Himalayas', 'locationRestrictions: ' . (empty($restrictions) ? '[] (worldwide)' : '[' . implode(', ', array_slice($restrictions, 0, 6)) . (count($restrictions) > 6 ? ' … (' . count($restrictions) . ' total)' : '') . ']'));
            $elig['remote'] = true;
            if (empty($restrictions)) {
                $elig['scope'] = 'worldwide';
                $location = 'Remote — Worldwide';
            } else {
                $elig['scope'] = 'countries';
                $elig['countries'] = $countries;
                $location = count($restrictions) <= 3
                    ? 'Remote — ' . implode(', ', $restrictions)
                    : 'Remote — ' . count($restrictions) . ' countries';
            }
            $tz = (array) ($j['timezoneRestrictions'] ?? []);
            if (!empty($tz)) {
                $elig['tzNote'] = 'timezone restrictions on listing';
            }
            $tags = array_merge(
                array_map('strval', (array) ($j['categories'] ?? [])),
                array_map('strval', (array) ($j['parentCategories'] ?? []))
            );
            $desc = mb_substr(self::strip_html((string) ($j['excerpt'] ?? '') . ' ' . (string) ($j['description'] ?? '')), 0, 3000);
            $out[] = [
                'title' => trim((string) ($j['title'] ?? '')),
                'company' => trim((string) ($j['companyName'] ?? '')),
                'location' => $location,
                'url' => trim((string) ($j['applicationLink'] ?? '')), // Himalayas terms: apply via applicationLink unchanged
                'datePosted' => self::date_str($j['pubDate'] ?? ''),
                'source' => 'Himalayas',
                'jobType' => trim((string) ($j['employmentType'] ?? '')),
                'tags' => $tags,
                'eligibility' => $elig,
                '_levelHint' => self::himalayas_level((array) ($j['seniority'] ?? [])),
                '_desc' => $desc,
            ];
        }
        return $out;
    }

    /**
     * Himalayas searches for Nigeria + Canada (fixed country lanes — the
     * student's own location never leaves the server). Field query goes
     * deepest, with entry/mid seniority lanes so junior fits exist.
     */
    private static function fetch_himalayas(?string $field): array {
        $fieldQuery = ($field !== null && isset(self::fields()[$field])) ? self::fields()[$field][2] : 'data analyst';
        $core = ['data analyst', 'digital marketing', 'excel', 'business analyst', 'customer support', 'data entry'];
        $plan = []; // [query, country, page, seniority|null]
        foreach (['Nigeria', 'Canada'] as $country) {
            for ($p = 1; $p <= 3; $p++) {
                $plan[] = [$fieldQuery, $country, $p, null];
            }
            $plan[] = [$fieldQuery, $country, 1, 'Entry-level'];
            $plan[] = [$fieldQuery, $country, 1, 'Mid-level'];
            foreach ($core as $q) {
                if ($q !== $fieldQuery) {
                    $plan[] = [$q, $country, 1, null];
                }
            }
        }
        $out = [];
        $seenGuid = [];
        foreach ($plan as [$q, $country, $page, $seniority]) {
            $url = 'https://himalayas.app/jobs/api/search?q=' . urlencode($q) . '&country=' . urlencode($country) . '&page=' . $page;
            if ($seniority !== null) {
                $url .= '&seniority=' . urlencode($seniority);
            }
            $data = self::get_json($url);
            if ($data === null) {
                continue; // per-source failure isolation: skip this lane
            }
            foreach (self::normalize_himalayas($data) as $job) {
                $guid = strtolower($job['url']);
                if ($guid !== '' && isset($seenGuid[$guid])) {
                    continue;
                }
                $seenGuid[$guid] = true;
                $out[] = $job;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------- MyJobMag

    private static function myjobmag_store_file(): string {
        $uploads = wp_upload_dir();
        $dir = $uploads['basedir'] . '/svrb-jobs-cache';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
            @file_put_contents($dir . '/index.html', '');
        }
        return $dir . '/myjobmag-store.json';
    }

    /** Register the hourly accumulation poll (MyJobMag's feed is a rolling latest-100 window). */
    public static function register_cron(): void {
        add_action(self::MYJOBMAG_HOOK, [self::class, 'poll_myjobmag']);
        add_action('init', static function (): void {
            if (!wp_next_scheduled(self::MYJOBMAG_HOOK)) {
                wp_schedule_event(time() + 300, 'hourly', self::MYJOBMAG_HOOK);
            }
        });
    }

    private static function myjobmag_level(string $experience): ?int {
        $e = strtolower(trim($experience));
        if ($e === '' || preg_match('/^-\s*years?$/', $e)) {
            return null;
        }
        if (preg_match('/(\d{1,2})\s*-\s*(\d{1,2})/', $e, $m)) {
            $min = (int) $m[1];
            $max = (int) $m[2];
        } elseif (preg_match('/(\d{1,2})/', $e, $m)) {
            $min = $max = (int) $m[1];
        } else {
            return null;
        }
        if ($max <= 2) {
            return 1;
        }
        if ($min >= 5) {
            return 3;
        }
        if ($min >= 2) {
            return 2;
        }
        return 1;
    }

    private static function myjobmag_date(string $value): string {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        try {
            $dt = new DateTimeImmutable($value, new DateTimeZone('Africa/Lagos'));
            return $dt->format('Y-m-d');
        } catch (Throwable $e) {
            return self::date_str($value);
        }
    }

    private static function normalize_myjobmag_item(SimpleXMLElement $item): ?array {
        $id = trim((string) $item->id);
        $title = trim((string) $item->position) ?: trim((string) $item->title);
        $url = trim((string) $item->link);
        if ($id === '' || $title === '' || $url === '') {
            return null;
        }
        $loc = trim((string) $item->location);
        $cityArea = trim((string) $item->city_area);
        $working = trim((string) $item->working_hours);
        $remote = stripos($working, 'remote') !== false || stripos($title, 'remote') !== false;
        $place = $cityArea !== '' ? $cityArea : ($loc !== '' && strtolower($loc) !== 'all' ? $loc : 'Nigeria');
        $location = strtolower($loc) === 'all' || $loc === ''
            ? 'Nigeria (nationwide)'
            : ($cityArea !== '' ? $cityArea . ', ' : '') . $loc . ', Nigeria';
        $elig = self::elig_base('MyJobMag', 'location: "' . $loc . '" (Nigeria board)');
        $elig['scope'] = 'countries';
        $elig['countries'] = ['NG'];
        $elig['place'] = $place;
        $elig['placeCountry'] = 'NG';
        $elig['remote'] = $remote;
        $contract = trim((string) $item->contract);
        $jobType = trim($contract . ($working !== '' ? ' · ' . $working : ''), ' ·');
        $desc = mb_substr(self::strip_html((string) $item->introduction . ' ' . (string) $item->description), 0, 3000);
        return [
            'id' => $id,
            'title' => $title,
            'company' => trim((string) $item->company),
            'location' => $location,
            'url' => $url,
            'datePosted' => self::myjobmag_date((string) $item->pubDate),
            'expiry' => self::myjobmag_date((string) $item->expiryDate),
            'source' => 'MyJobMag',
            'jobType' => $jobType,
            'tags' => array_values(array_filter([trim((string) $item->industry), trim((string) $item->studies)])),
            'eligibility' => $elig,
            '_levelHint' => self::myjobmag_level((string) $item->experience),
            '_desc' => $desc,
        ];
    }

    /**
     * Hourly poll: fetch the rolling feed, merge by job id into the
     * accumulation store, prune expired / older-than-30-day jobs.
     * @return array{fetched:int, stored:int}
     */
    public static function poll_myjobmag(): array {
        $file = self::myjobmag_store_file();
        $store = ['fetchedAt' => 0, 'jobs' => []];
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded) && isset($decoded['jobs']) && is_array($decoded['jobs'])) {
                $store = $decoded;
            }
        }
        $resp = wp_remote_get(self::MYJOBMAG_FEED, [
            'timeout' => 20,
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/rss+xml, application/xml, text/xml'],
        ]);
        $fetched = 0;
        if (!is_wp_error($resp) && (int) wp_remote_retrieve_response_code($resp) === 200) {
            $xml = @simplexml_load_string((string) wp_remote_retrieve_body($resp));
            if ($xml !== false && isset($xml->channel->item)) {
                foreach ($xml->channel->item as $item) {
                    $job = self::normalize_myjobmag_item($item);
                    if ($job !== null) {
                        $store['jobs'][$job['id']] = $job;
                        $fetched++;
                    }
                }
            }
        }
        $cutoff = gmdate('Y-m-d', time() - self::RECENCY_DAYS * DAY_IN_SECONDS);
        $today = gmdate('Y-m-d');
        foreach ($store['jobs'] as $id => $job) {
            $posted = (string) ($job['datePosted'] ?? '');
            $expiry = (string) ($job['expiry'] ?? '');
            if ($posted === '' || $posted < $cutoff || ($expiry !== '' && $expiry < $today)) {
                unset($store['jobs'][$id]);
            }
        }
        if (count($store['jobs']) > 3000) {
            uasort($store['jobs'], static fn($a, $b) => strcmp((string) $b['datePosted'], (string) $a['datePosted']));
            $store['jobs'] = array_slice($store['jobs'], 0, 3000, true);
        }
        $store['fetchedAt'] = time();
        @file_put_contents($file, wp_json_encode($store));
        return ['fetched' => $fetched, 'stored' => count($store['jobs'])];
    }

    /** Accumulated MyJobMag jobs for the pool; polls first if the store is stale (>1h) so accumulation never depends on cron alone. */
    private static function myjobmag_jobs(): array {
        $file = self::myjobmag_store_file();
        $stale = !is_file($file) || (time() - (int) filemtime($file)) >= 3600;
        if ($stale) {
            self::poll_myjobmag();
        }
        if (!is_file($file)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded) || !isset($decoded['jobs']) || !is_array($decoded['jobs'])) {
            return [];
        }
        $out = [];
        foreach ($decoded['jobs'] as $job) {
            if (is_array($job)) {
                unset($job['id'], $job['expiry']);
                $out[] = $job;
            }
        }
        return $out;
    }

    /**
     * Fetch + pool all sources. Cached 6h (pool-v2: eligibility-aware).
     * Himalayas + MyJobMag are the Nigeria/Canada backbone; Arbeitnow +
     * RemoteOK stay behind the eligibility layer. Remotive retired.
     * @return array{jobs:array, fetchedAt:string, fetchedTs:int, field:?string, sources:array}
     */
    /** File cache path (transients reject multi-MB pool payloads silently). */
    private static function pool_cache_file(?string $field): string {
        $uploads = wp_upload_dir();
        $dir = $uploads['basedir'] . '/svrb-jobs-cache';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
            @file_put_contents($dir . '/index.html', '');
        }
        return $dir . '/pool-v2-' . ($field ?? 'general') . '.json'; // v2: eligibility-aware; v1 caches are never read
    }

    private static function pool(?string $field): array {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180); // phpcs:ignore -- pool rebuild fetches 3 public APIs
        }
        $cacheFile = self::pool_cache_file($field);
        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < self::CACHE_TTL) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['jobs'], $cached['fetchedAt'])) {
                return $cached;
            }
        }
        $raw = [];
        $sources = [];

        $himalayas = self::fetch_himalayas($field);
        $sources['Himalayas'] = count($himalayas);
        $raw = array_merge($raw, $himalayas);

        $myjobmag = self::myjobmag_jobs();
        $sources['MyJobMag'] = count($myjobmag);
        $raw = array_merge($raw, $myjobmag);

        $arbeitCount = 0;
        for ($page = 1; $page <= 5; $page++) {
            $data = self::get_json('https://www.arbeitnow.com/api/job-board-api?page=' . $page);
            if ($data === null) {
                break;
            }
            $jobs = self::normalize_arbeitnow($data);
            $arbeitCount += count($jobs);
            $raw = array_merge($raw, $jobs);
        }
        $sources['Arbeitnow'] = $arbeitCount;

        $data = self::get_json('https://remoteok.com/api');
        $okCount = 0;
        if ($data !== null) {
            $jobs = self::normalize_remoteok($data);
            $okCount = count($jobs);
            $raw = array_merge($raw, $jobs);
        }
        $sources['RemoteOK'] = $okCount;

        $cutoff = gmdate('Y-m-d', time() - self::RECENCY_DAYS * DAY_IN_SECONDS);
        $seen = [];
        $seenTitleCompany = [];
        $pool = [];
        foreach ($raw as $job) {
            if ($job['title'] === '' || $job['url'] === '' || $job['datePosted'] === '' || $job['datePosted'] < $cutoff) {
                continue;
            }
            if (!isset($job['eligibility']) || !is_array($job['eligibility'])) {
                $job['eligibility'] = self::parse_eligibility((string) $job['location'], (string) $job['source'], (string) $job['title'], (string) ($job['_desc'] ?? ''));
            }
            if (self::blocked_job((string) $job['title'], (string) ($job['_desc'] ?? ''), $job['eligibility'])) {
                continue;
            }
            $urlKey = (string) preg_replace('/arbeitnow\.[a-z]{2,3}/', 'arbeitnow.com', strtolower($job['url']));
            $key = SVRB_Scoring::normalize($job['title']) . '|' . SVRB_Scoring::normalize($job['company']) . '|' . $urlKey;
            if (isset($seen[$key])) {
                continue;
            }
            // Secondary dedupe: same role via two boards within a week.
            // Source order (Himalayas, MyJobMag, Arbeitnow, RemoteOK)
            // means the more direct/local listing wins.
            $tcKey = SVRB_Scoring::normalize($job['title']) . '|' . SVRB_Scoring::normalize($job['company']);
            if (isset($seenTitleCompany[$tcKey])) {
                $diffDays = abs((strtotime($job['datePosted']) - strtotime($seenTitleCompany[$tcKey])) / DAY_IN_SECONDS);
                if ($diffDays <= 7) {
                    continue;
                }
            }
            $seen[$key] = true;
            $seenTitleCompany[$tcKey] = $job['datePosted'];
            // Precompute ranking inputs once (pool build), so per-student
            // ranking stays fast. The title decides the field when it
            // carries any field signal; tags only fill in when it does
            // not — a Copywriter whose tags mention data entry is
            // marketing, and a data center is not data analytics.
            $titleScores = self::field_scores($job['title']);
            $titleField = self::best_field($titleScores);
            if ($titleField === null) {
                $titleField = self::best_field(self::field_scores(implode(' ', $job['tags'])));
            }
            if (preg_match('/data cent(er|re)/i', $job['title'])) {
                $titleField = 'operations';
            }
            $job['_titleField'] = $titleField;
            $job['_descField'] = self::best_field(self::field_scores($job['_desc']));
            $job['_hay'] = implode(' ', SVRB_Scoring::tokens($job['title'] . ' ' . $job['company'] . ' ' . implode(' ', $job['tags']) . ' ' . mb_substr($job['_desc'], 0, 2000)));
            unset($job['_desc']); // ranking uses _hay; keep the cache file lean
            $pool[] = $job;
        }

        $out = [
            'jobs' => $pool,
            'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'fetchedTs' => time(),
            'field' => $field,
            'sources' => $sources,
        ];
        @file_put_contents($cacheFile, wp_json_encode($out));
        return $out;
    }

    // ------------------------------------------------------------- ranking

    /**
     * Job seniority: 1 junior, 2 unspecified/mid, 3 senior. A structured
     * hint from the source (Himalayas seniority[], MyJobMag experience)
     * beats title guessing — except an explicit senior title, which
     * always wins (a "Senior X" is never a junior fit).
     */
    private static function job_level(string $title, ?int $hint = null): int {
        $t = ' ' . strtolower($title) . ' ';
        // Academic faculty titles are never junior fits, even when they
        // contain "assistant" (Assistant Lecturer).
        if (preg_match('/\b(lecturer|professor|faculty|dean|provost)\b/i', $title)) {
            return 3;
        }
        foreach (self::senior_terms() as $term) {
            if (preg_match('/\b' . preg_quote(trim($term), '/') . '\b/i', $title)) {
                return 3;
            }
        }
        if ($hint !== null) {
            return $hint;
        }
        foreach (self::junior_terms() as $term) {
            if (preg_match('/\b' . preg_quote(trim($term), '/') . '\b/i', $title)) {
                return 1;
            }
        }
        return 2;
    }

    /** Skills too generic to prove field fit on their own. */
    private static function generic_skills(): array {
        return ['excel','microsoft excel','microsoft word','word','powerpoint','communication','report writing','data entry','attention to detail','problem solving','teamwork','time management','microsoft office','computer skills','typing'];
    }

    private static function rank(array $poolJobs, array $profile): array {
        $fits = [];
        $stretch = [];
        $excludedByEligibility = 0;
        $studentCountry = $profile['country'] ?? null;
        $listedSkills = $profile['listedSkills'] ?? $profile['skills'];
        $allSkills = $profile['skills'];
        $generic = self::generic_skills();
        $locTokens = SVRB_Scoring::tokens($profile['location']);
        // Precompute skill match forms once (ranking runs over ~1,500 jobs).
        $listedForms = [];
        foreach ($listedSkills as $skill) {
            $listedForms[$skill] = SVRB_Scoring::term_forms($skill);
        }
        $derivedForms = [];
        foreach ($allSkills as $skill) {
            if (!in_array($skill, $listedSkills, true)) {
                $derivedForms[$skill] = SVRB_Scoring::term_forms($skill);
            }
        }
        foreach ($poolJobs as $job) {
            $hayTokens = isset($job['_hay']) ? explode(' ', (string) $job['_hay']) : SVRB_Scoring::tokens($job['title'] . ' ' . $job['company'] . ' ' . implode(' ', $job['tags']) . ' ' . ($job['_desc'] ?? ''));
            // Only skills the resume itself lists count as proof. Derived
            // field keywords (e.g. "Statistics" from a degree) add a little
            // weight but can never carry a fit on their own.
            $matchedListed = [];
            $specificListed = [];
            foreach ($listedForms as $skill => $forms) {
                if (SVRB_Scoring::matches_forms($forms, $hayTokens)) {
                    $matchedListed[] = $skill;
                    if (!in_array(SVRB_Scoring::normalize($skill), $generic, true)) {
                        $specificListed[] = $skill;
                    }
                }
            }
            $matchedDerived = [];
            foreach ($derivedForms as $skill => $forms) {
                if (SVRB_Scoring::matches_forms($forms, $hayTokens)) {
                    $matchedDerived[] = $skill;
                }
            }
            $matchedSkills = array_merge($matchedListed, $matchedDerived);
            // Field is read from the title/tags first — a Sales Director
            // whose description mentions Excel is not a data role.
            $titleField = $job['_titleField'] ?? self::best_field(self::field_scores($job['title'] . ' ' . implode(' ', $job['tags'])));
            $fieldMatch = ($profile['field'] !== null && $titleField === $profile['field']);
            $titleFieldDiffers = ($titleField !== null && $profile['field'] !== null && $titleField !== $profile['field']);
            if ($titleFieldDiffers && count($specificListed) < 2) {
                continue;
            }
            $jLevel = self::job_level($job['title'], isset($job['_levelHint']) ? $job['_levelHint'] : null);
            // Subfield guard: ML/AI-engineering titles need a programming
            // skill on the resume — an Excel reporting profile is not a
            // fit for an ML internship, junior or not.
            if (preg_match('/machine learning|ml engineer|ai engineer|data scientist|data engineer|computer vision|deep learning|\bnlp\b|genai|llm/i', $job['title'])) {
                $progSkills = ['python','sql','machine learning','tensorflow','pytorch','scikit','pandas','spark','java','javascript','r programming','deep learning'];
                $hasProg = false;
                foreach ($listedSkills as $ls) {
                    if (in_array(SVRB_Scoring::normalize($ls), $progSkills, true)) {
                        $hasProg = true;
                        break;
                    }
                }
                if (!$hasProg) {
                    continue;
                }
            }
            // Intern/trainee roles are not fits for an experienced
            // profile (a mid-level analyst is not matched downwards).
            if (($profile['level'] ?? 1) >= 2 && preg_match('/\b(intern|internship|trainee|apprentice)\b/i', $job['title'])) {
                continue;
            }
            // Academic roles need degree evidence on the resume.
            if (preg_match('/\b(lecturer|professor|faculty|graduate assistant|research assistant|teaching assistant)\b/i', $job['title'])
                && empty($profile['hasDegree'])) {
                continue;
            }
            $passes = ($fieldMatch && count($matchedListed) >= 1)
                || ($fieldMatch && $jLevel === 1)
                || count($specificListed) >= 2
                || ($titleField === null && count($specificListed) >= 1 && count($matchedSkills) >= 2);
            if (!$passes) {
                continue;
            }
            // Eligibility gate: a role that states another country only
            // is a dead end for this student — excluded entirely, never
            // a fit and never a stretch.
            $elig = (isset($job['eligibility']) && is_array($job['eligibility']))
                ? $job['eligibility']
                : self::parse_eligibility((string) $job['location'], (string) $job['source'], (string) $job['title'], '');
            $verdict = self::eligibility_verdict($elig, $studentCountry);
            if ($verdict['exclude']) {
                $excludedByEligibility++;
                continue;
            }
            $pLevel = $profile['level'];
            $explicitSenior = ($jLevel === 3);
            $explicitJunior = ($jLevel === 1);

            $score = count($specificListed) * 10 + (count($matchedSkills) - count($specificListed)) * 3
                + ($fieldMatch ? 15 : 0);
            $ageDays = max(0, (int) ((time() - strtotime($job['datePosted'])) / DAY_IN_SECONDS));
            if ($ageDays <= 3) {
                $score += 5;
            } elseif ($ageDays <= 7) {
                $score += 3;
            } elseif ($ageDays <= 14) {
                $score += 1;
            } elseif ($ageDays > 21) {
                $score -= 8; // stale listings sink below fresher fits
            }
            // Eligibility tier replaces the old blanket "remote" boost:
            // remote-ness alone earns nothing; remote + eligible does.
            $score += $verdict['boost'];
            $remote = !empty($elig['remote']);
            $locLow = strtolower($job['location'] . ' ' . (string) ($elig['place'] ?? ''));
            foreach ($locTokens as $lt) {
                if (strlen($lt) >= 3 && strpos($locLow, $lt) !== false) {
                    $score += 4;
                    break;
                }
            }
            if ($explicitJunior && $pLevel === 1) {
                $score += 6;
            }

            $reasons = [];
            $reasonSkills = array_merge($specificListed, array_diff($matchedSkills, $specificListed));
            if (!empty($reasonSkills)) {
                $reasons[] = 'Matches your ' . implode(' + ', array_slice($reasonSkills, 0, 3));
            }
            if ($fieldMatch) {
                $reasons[] = 'In your field (' . $profile['fieldLabel'] . ')';
            }
            if ($explicitJunior) {
                $reasons[] = 'Junior-level role';
            } elseif ($explicitSenior) {
                $reasons[] = 'Asks for senior experience';
            } else {
                $reasons[] = 'Level not stated in the title';
            }
            if ($remote) {
                $reasons[] = 'Remote';
            }

            $entry = [
                'title' => $job['title'],
                'company' => $job['company'] !== '' ? $job['company'] : 'Company not stated',
                'location' => $job['location'],
                'url' => $job['url'],
                'datePosted' => $job['datePosted'],
                'source' => $job['source'],
                'jobType' => $job['jobType'],
                'matchedSkills' => $matchedSkills,
                'reasons' => $reasons,
                'eligibilityLabel' => $verdict['label'],
                'eligibilityScope' => (string) ($elig['scope'] ?? 'unknown'),
                'eligibilityCountries' => array_values((array) ($elig['countries'] ?? [])),
                'eligibilityEvidence' => (string) ($elig['evidence'] ?? ''),
                'score' => $score,
                'ageDays' => $ageDays,
            ];

            if ($explicitSenior && $pLevel < 3) {
                $stretch[] = $entry; // never a "fit" below a senior profile
            } elseif ($jLevel <= $pLevel || $jLevel === 2) {
                $fits[] = $entry;
            } else {
                $stretch[] = $entry;
            }
        }
        $sort = static function ($a, $b) {
            return ($b['score'] <=> $a['score']) ?: ($a['ageDays'] <=> $b['ageDays']);
        };
        usort($fits, $sort);
        usort($stretch, $sort);
        return [
            'fits' => array_slice($fits, 0, 8),
            'stretch' => array_slice($stretch, 0, 3),
            'excludedByEligibility' => $excludedByEligibility,
        ];
    }

    // --------------------------------------------------------------- entry

    /**
     * Full payload for one stored translation.
     * @return array{profile:array, mismatch:?array, fits:array, stretch:array, fetchedAt:string, sources:array, note:string}
     */
    public static function for_translation(array $row, array $presented): array {
        $resume = (array) ($presented['result']['resume'] ?? []);
        $original = (string) $row['original_text'];
        $profile = self::profile($resume, $original);

        $pool = self::pool($profile['field']);
        $ranked = self::rank($pool['jobs'], $profile);

        $mismatch = null;
        $hasJob = !empty($presented['hasJob']);
        if ($hasJob) {
            $keywords = (array) ($presented['result']['keywords'] ?? []);
            $target = self::target_of(
                (string) ($presented['result']['jobTitle'] ?? ''),
                (string) $row['job_description'],
                $keywords
            );
            $scoreAfter = $presented['scoreAfter'] ?? null;
            $levelGap = $target['level'] > $profile['level'];
            $fieldGap = ($target['field'] !== null && $profile['field'] !== null && $target['field'] !== $profile['field']);
            $lowScore = ($scoreAfter !== null && $scoreAfter < 50);
            if ($levelGap || $fieldGap || $lowScore) {
                $topGap = null;
                $groups = (array) ($presented['result']['gaps']['groups'] ?? []);
                foreach ($groups as $g) {
                    foreach ((array) ($g['skills'] ?? []) as $s) {
                        if (($s['importance'] ?? '') === 'must') {
                            $topGap = ['term' => (string) $s['term'], 'course' => $g['course']];
                            break 2;
                        }
                    }
                }
                if ($topGap === null && !empty($groups)) {
                    $g = $groups[0];
                    $topGap = ['term' => (string) ($g['skills'][0]['term'] ?? ''), 'course' => $g['course']];
                }
                $mismatch = [
                    'levelGap' => $levelGap,
                    'fieldGap' => $fieldGap,
                    'lowScore' => $lowScore,
                    'scoreAfter' => $scoreAfter,
                    'targetLevelLabel' => $target['levelLabel'],
                    'targetFieldLabel' => $target['fieldLabel'],
                    'topGap' => $topGap,
                ];
            }
        }

        $note = '';
        if (empty($ranked['fits']) && empty($ranked['stretch'])) {
            $note = 'No live listings matched your profile in the last ' . self::RECENCY_DAYS . ' days on the boards we check (Himalayas, MyJobMag, Arbeitnow, RemoteOK). New roles appear daily — check back after your next translation, and keep building the skills in your gap report.';
        } elseif (count($ranked['fits']) < 3) {
            $note = 'Only a few live roles match your profile right now — we would rather show you fewer honest matches than pad the list with roles that do not fit. New listings appear daily.';
        }
        $excluded = (int) ($ranked['excludedByEligibility'] ?? 0);
        if ($excluded > 0) {
            $sentence = $excluded . ($excluded === 1 ? ' role' : ' roles') . ' matched your skills but state another country only, so we left ' . ($excluded === 1 ? 'it' : 'them') . ' out.';
            $note = $note === '' ? $sentence : $note . ' ' . $sentence;
        }

        return [
            'profile' => [
                'fieldLabel' => $profile['fieldLabel'],
                'levelLabel' => $profile['levelLabel'],
                'years' => $profile['years'],
                'skills' => array_slice($profile['skills'], 0, 8),
                'location' => $profile['location'],
                'country' => $profile['country'],
                'countryName' => $profile['countryName'],
            ],
            'mismatch' => $mismatch,
            'fits' => $ranked['fits'],
            'stretch' => $ranked['stretch'],
            'excludedByEligibility' => $excluded,
            'fetchedAt' => $pool['fetchedAt'],
            'sources' => $pool['sources'],
            'note' => $note,
        ];
    }
}
