<?php
/**
 * AI grading and posting-specific questions via the site's existing
 * SV_AI provider. Grading follows the published 100-point rubric:
 * correctness 40, clarity 20, structure 20, evidence 20.
 * Honesty: grade only what the user said. Strong-answer guidance teaches
 * structure with placeholders from the user's own answer. It never
 * invents experience, employers or numbers for the user.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVIP_AI {

    public const RUBRIC = [
        'correctness' => ['label' => 'Correctness', 'max' => 40, 'about' => 'Is the answer right and complete for this question?'],
        'clarity' => ['label' => 'Clarity', 'max' => 20, 'about' => 'Is it easy to follow, in plain words?'],
        'structure' => ['label' => 'Structure', 'max' => 20, 'about' => 'Does it flow in a clear order, like situation, action, result?'],
        'evidence' => ['label' => 'Evidence', 'max' => 20, 'about' => 'Does it use real examples or proof from your own experience?'],
    ];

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
    private static function clean(string $s, int $max = 1200): string {
        $s = str_replace(['*', '#', '`'], '', $s);
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        return mb_substr($s, 0, $max);
    }

    private static function clean_list($v, int $maxItems = 4, int $maxLen = 300): array {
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
     * Grade one answer.
     * @return array|WP_Error {scores{correctness,clarity,structure,evidence}, total,
     *   verdict, feedback, strengths[], fixes[], strongOutline, followUp, gapTopic}
     */
    public static function grade(array $question, string $answer, string $trackLabel, string $levelLabel) {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return new WP_Error('svip_ai_unavailable', 'Grading is temporarily unavailable. Your answer is saved on this screen. Please try again in a moment.');
        }
        $system = 'You are a fair, encouraging interview coach at Skillzversity. You grade practice answers honestly against a published rubric. You grade ONLY what the candidate actually said. You never invent experience, employers, skills or numbers for the candidate. Strong-answer guidance teaches structure using placeholders like [your example] or words taken from the candidate answer. Output ONLY a single valid JSON object, no markdown, no asterisks, plain language a beginner can follow.';
        $prompt = <<<PROMPT
Grade this practice interview answer.

ROLE TRACK: {$trackLabel}
LEVEL: {$levelLabel}
QUESTION TYPE: {$question['type']}
QUESTION: {$question['question']}
WHAT A STRONG ANSWER COVERS: {$question['strong']}

CANDIDATE ANSWER:
{$answer}

RUBRIC, 100 points total:
- correctness, max 40: is the answer right and complete for this question?
- clarity, max 20: easy to follow, plain words, no rambling?
- structure, max 20: clear order, for example situation, action, result, or steps in sequence?
- evidence, max 20: real examples or proof from the candidate own experience? Vague claims score low. Specific true detail scores high.

HARD RULES:
- Grade only what the candidate said. If the answer is empty, off-topic or one short line, scores must be low and feedback must say why kindly.
- Never invent experience, employers, tools or numbers for the candidate.
- strongOutline: 3 to 5 short lines showing the shape of a strong answer, using placeholders in square brackets where the candidate must add their own true detail. Base it on what they already said where possible.
- fixes: the most useful improvements first, each one short and actionable.
- followUp: one realistic follow-up question an interviewer would ask next, based on this answer.
- gapTopic: the single skill topic this answer most needs work on, 1 to 3 words, for example sql joins, pivot tables, communication. Use an empty string if the answer is already strong.
- verdict: one honest sentence, kind and direct.

Return JSON with EXACTLY this shape:
{
  "scores": {"correctness": 0, "clarity": 0, "structure": 0, "evidence": 0},
  "verdict": "string",
  "feedback": "string, 2 to 4 sentences explaining the scores",
  "strengths": ["string"],
  "fixes": ["string"],
  "strongOutline": ["string"],
  "followUp": "string",
  "gapTopic": "string"
}
PROMPT;
        $data = null;
        for ($attempt = 0; $attempt < 2 && $data === null; $attempt++) {
            $raw = SV_AI::complete($prompt, $system);
            if (is_wp_error($raw)) {
                return new WP_Error('svip_ai_failed', 'Grading could not finish just now. Your answer is still on this screen. Please press grade again.');
            }
            $data = self::parse_json((string) $raw);
            if ($data !== null && (!isset($data['scores']) || !is_array($data['scores']))) {
                $data = null;
            }
        }
        if ($data === null || !isset($data['scores']) || !is_array($data['scores'])) {
            return new WP_Error('svip_ai_parse', 'Grading returned an unreadable result. Your answer is still on this screen. Please press grade again.');
        }
        $scores = [];
        $total = 0;
        foreach (self::RUBRIC as $key => $meta) {
            $v = (int) round((float) ($data['scores'][$key] ?? 0));
            $v = max(0, min($meta['max'], $v));
            $scores[$key] = $v;
            $total += $v;
        }
        return [
            'scores' => $scores,
            'total' => $total,
            'verdict' => self::clean((string) ($data['verdict'] ?? ''), 300),
            'feedback' => self::clean((string) ($data['feedback'] ?? ''), 900),
            'strengths' => self::clean_list($data['strengths'] ?? [], 4),
            'fixes' => self::clean_list($data['fixes'] ?? [], 4),
            'strongOutline' => self::clean_list($data['strongOutline'] ?? [], 5, 400),
            'followUp' => self::clean((string) ($data['followUp'] ?? ''), 300),
            'gapTopic' => self::clean((string) ($data['gapTopic'] ?? ''), 60),
        ];
    }

    /**
     * Generate posting-specific questions from a pasted job posting.
     * @return array|WP_Error list of question rows in bank shape
     */
    public static function questions_from_posting(string $posting, string $levelLabel, int $count) {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return new WP_Error('svip_ai_unavailable', 'AI is temporarily unavailable.');
        }
        $system = 'You write realistic interview practice questions from a job posting. Output ONLY a single valid JSON object, no markdown, no asterisks.';
        $prompt = <<<PROMPT
Read this job posting and write exactly {$count} interview practice questions for a {$levelLabel} candidate applying for this exact job.

Mix the types: at least one behavioural question, the rest technical or role questions based on the real skills and duties in the posting. Do not ask about anything the posting does not mention. Keep each question one or two sentences.

For each question give:
- type: behavioural, technical or role
- topic: the skill it tests, 1 to 3 words
- question: the question text
- strong: one sentence on what a strong answer covers

Return JSON with EXACTLY this shape:
{"jobTitle": "string", "questions": [{"type": "string", "topic": "string", "question": "string", "strong": "string"}]}

JOB POSTING:
{$posting}
PROMPT;
        $raw = SV_AI::complete($prompt, $system);
        if (is_wp_error($raw)) {
            return $raw;
        }
        $data = self::parse_json((string) $raw);
        if ($data === null || empty($data['questions']) || !is_array($data['questions'])) {
            return new WP_Error('svip_ai_parse', 'Could not build questions from that posting.');
        }
        $out = [];
        foreach ($data['questions'] as $i => $q) {
            if (!is_array($q) || trim((string) ($q['question'] ?? '')) === '') {
                continue;
            }
            $type = in_array(($q['type'] ?? ''), ['behavioural', 'technical', 'role'], true) ? $q['type'] : 'role';
            $out[] = [
                'id' => 'posting-' . ($i + 1),
                'track' => 'posting',
                'level' => 'all',
                'type' => $type,
                'topic' => self::clean((string) ($q['topic'] ?? 'role skills'), 60),
                'question' => self::clean((string) $q['question'], 500),
                'strong' => self::clean((string) ($q['strong'] ?? ''), 400),
                'custom' => 0,
            ];
            if (count($out) >= $count) {
                break;
            }
        }
        if (count($out) < 2) {
            return new WP_Error('svip_ai_parse', 'Could not build questions from that posting.');
        }
        return ['jobTitle' => self::clean((string) ($data['jobTitle'] ?? ''), 120), 'questions' => $out];
    }
}
