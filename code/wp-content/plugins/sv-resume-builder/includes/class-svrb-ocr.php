<?php
/**
 * Photo-of-paper-resume OCR (Chris approved 2026-12-24, phase 2).
 * Reuses the site's existing SV_AI provider settings (Gemini vision).
 * No new paid service. The image is sent to the AI provider for
 * transcription only; it is never stored on this server. The user
 * reviews and corrects the text before anything is generated.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVRB_OCR {

    private const PROMPT = 'Transcribe ALL text visible in this resume photo exactly as written. '
        . 'Keep line breaks and section order. Do not add, fix, translate or invent anything. '
        . 'If a word is unreadable, write [unclear] in its place. Output only the transcribed text.';

    /** @return string|WP_Error transcribed text */
    public static function extract(string $base64, string $mime) {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return new WP_Error('svrb_ocr_unavailable', 'Photo reading is unavailable right now. Please paste your resume text instead.');
        }
        $settings = SV_AI::settings();
        if (($settings['provider'] ?? '') !== 'gemini' || empty($settings['api_key'])) {
            return new WP_Error('svrb_ocr_unavailable', 'Photo reading is unavailable right now. Please paste your resume text instead.');
        }
        $model = !empty($settings['model']) ? (string) $settings['model'] : SV_AI::default_model('gemini');
        $chain = array_values(array_unique(array_filter([
            preg_replace('#^models/#', '', trim($model)),
            'gemini-3.5-flash-lite',
            'gemini-flash-lite-latest',
            'gemini-3.1-flash-lite',
        ])));
        $body = [
            'contents' => [[
                'parts' => [
                    ['text' => self::PROMPT],
                    ['inline_data' => ['mime_type' => $mime, 'data' => $base64]],
                ],
            ]],
            'generationConfig' => ['temperature' => 0.1, 'maxOutputTokens' => 4096],
        ];
        $lastError = null;
        foreach ($chain as $candidate) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode((string) $candidate) . ':generateContent';
            $response = wp_remote_post($url, [
                'timeout' => 60,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'x-goog-api-key' => (string) $settings['api_key'],
                ],
                'body' => wp_json_encode($body),
            ]);
            if (is_wp_error($response)) {
                $lastError = $response;
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if ($code >= 200 && $code < 300 && is_array($data)) {
                $text = '';
                foreach ((array) ($data['candidates'][0]['content']['parts'] ?? []) as $part) {
                    if (!empty($part['thought'])) {
                        continue;
                    }
                    $text .= (string) ($part['text'] ?? '');
                }
                $text = trim($text);
                if ($text !== '') {
                    return mb_substr($text, 0, 24000);
                }
                return new WP_Error('svrb_ocr_empty', 'We could not read text in that photo. Try a clearer, straight-on photo with good light, or paste your resume text.');
            }
            $lastError = new WP_Error('svrb_ocr_http', 'Photo reading failed. Please try again, or paste your resume text.');
            if (!in_array($code, [404, 500, 503], true)) {
                break;
            }
        }
        return $lastError ?: new WP_Error('svrb_ocr_failed', 'Photo reading failed. Please try again, or paste your resume text.');
    }
}
