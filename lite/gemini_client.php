<?php
/**
 * RE_LOCATE Lite — Gemini Interactions API (v1) PHP Client
 * Uses the modern Interactions API (`POST /v1/interactions`) with `gemini-helium`
 * and stateful multi-turn context via `previous_interaction_id`.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Extracts trailing text output from an Interactions API response `steps` array.
 */
function extractGeminiInteractionText(array $response): string
{
    $steps = $response['steps'] ?? [];
    if (!is_array($steps) || empty($steps)) {
        // Fallback if an API variant returns top-level output_text
        if (!empty($response['output_text']) && is_string($response['output_text'])) {
            return trim($response['output_text']);
        }
        return '';
    }

    $trailingParts = [];
    for ($i = count($steps) - 1; $i >= 0; $i--) {
        $step = $steps[$i];
        if (!is_array($step)) {
            continue;
        }
        if (($step['type'] ?? '') === 'model_output') {
            $stepText = [];
            $content = $step['content'] ?? [];
            if (is_array($content)) {
                foreach ($content as $item) {
                    if (is_array($item) && ($item['type'] ?? '') === 'text' && isset($item['text'])) {
                        $stepText[] = (string) $item['text'];
                    }
                }
            }
            if (!empty($stepText)) {
                array_unshift($trailingParts, implode('', $stepText));
            }
        } elseif (!empty($trailingParts)) {
            break;
        }
    }

    return trim(implode("\n\n", $trailingParts));
}

/**
 * Sends a turn to the Gemini Interactions API (`v1/interactions`).
 *
 * @param array{
 *   input: string,
 *   system_instruction?: string,
 *   model?: string,
 *   previous_interaction_id?: string,
 *   temperature?: float,
 *   max_output_tokens?: int
 * } $params
 * @return array{
 *   ok: bool,
 *   text?: string,
 *   interaction_id?: string,
 *   model?: string,
 *   status?: string,
 *   usage?: array,
 *   error?: string,
 *   http_status?: int
 * }
 */
function callGeminiInteraction(array $params): array
{
    $apiKey = getLiteGeminiApiKey();
    if ($apiKey === '') {
        return [
            'ok' => false,
            'error' => 'GEMINI_API_KEY is not configured. Add GEMINI_API_KEY=your_key to lite/.env (or the root .env) and reload.',
            'http_status' => 400,
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'error' => 'PHP cURL extension is required to call the Gemini API.',
            'http_status' => 500,
        ];
    }

    $model = getLiteGeminiModel($params['model'] ?? null);
    $input = trim((string) ($params['input'] ?? ''));
    if ($input === '') {
        return [
            'ok' => false,
            'error' => 'Prompt input cannot be empty.',
            'http_status' => 400,
        ];
    }

    $payload = [
        'model' => $model,
        'input' => $input,
        'store' => true,
    ];

    $sysInstruction = trim((string) ($params['system_instruction'] ?? ''));
    if ($sysInstruction !== '') {
        // system_instruction is interaction-scoped; re-send on every turn
        $payload['system_instruction'] = $sysInstruction;
    }

    $prevId = trim((string) ($params['previous_interaction_id'] ?? ''));
    if ($prevId !== '') {
        $payload['previous_interaction_id'] = $prevId;
    }

    $genConfig = [];
    if (isset($params['temperature'])) {
        $genConfig['temperature'] = (float) $params['temperature'];
    } else {
        $genConfig['temperature'] = 0.35;
    }
    if (!empty($params['max_output_tokens']) && (int) $params['max_output_tokens'] > 0) {
        $genConfig['max_output_tokens'] = (int) $params['max_output_tokens'];
    }
    if (!empty($genConfig)) {
        $payload['generation_config'] = $genConfig;
    }

    $url = 'https://generativelanguage.googleapis.com/v1/interactions';
    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($jsonBody === false) {
        return [
            'ok' => false,
            'error' => 'Failed to serialize Gemini API request payload.',
            'http_status' => 500,
        ];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => $jsonBody,
    ]);

    $rawResponse = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($rawResponse === false || $curlErrNo !== 0) {
        return [
            'ok' => false,
            'error' => 'Network error contacting Gemini API: ' . ($curlErr ?: 'Unknown cURL failure'),
            'http_status' => 502,
        ];
    }

    $decoded = json_decode((string) $rawResponse, true);
    if (!is_array($decoded)) {
        return [
            'ok' => false,
            'error' => 'Unexpected non-JSON response from Gemini API (HTTP ' . $httpCode . ').',
            'http_status' => $httpCode ?: 502,
        ];
    }

    if ($httpCode >= 400 || isset($decoded['error'])) {
        $errMsg = $decoded['error']['message'] ?? ('Gemini API returned HTTP ' . $httpCode);
        return [
            'ok' => false,
            'error' => (string) $errMsg,
            'http_status' => $httpCode ?: 502,
        ];
    }

    $status = (string) ($decoded['status'] ?? 'completed');
    if ($status === 'failed') {
        $firstErr = $decoded['errors'][0]['message'] ?? 'Gemini interaction failed.';
        return [
            'ok' => false,
            'error' => (string) $firstErr,
            'http_status' => 502,
        ];
    }

    $text = extractGeminiInteractionText($decoded);
    if ($text === '') {
        $text = '(No text output returned by Gemini for this turn.)';
    }

    return [
        'ok' => true,
        'text' => $text,
        'interaction_id' => (string) ($decoded['id'] ?? ''),
        'model' => (string) ($decoded['model'] ?? $model),
        'status' => $status,
        'usage' => is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [],
        'http_status' => $httpCode ?: 200,
    ];
}
