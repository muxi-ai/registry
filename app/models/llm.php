<?php

declare(strict_types=1);

/**
 * Sends a prompt to OpenAI and returns the JSON object it answers with.
 *
 * tiny::openai() always sends "max_tokens", which GPT-5 and later reject. They
 * want "max_completion_tokens".
 */
class Llm extends TinyModel
{
    public const MODEL = 'gpt-5.4-mini';
    private const URL = 'https://api.openai.com/v1/chat/completions';

    /**
     * Build the request body
     */
    public static function payload(string $systemPrompt, string $userPrompt, int $maxTokens): array
    {
        return [
            'model' => self::MODEL,
            'max_completion_tokens' => $maxTokens,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];
    }

    /**
     * Read the JSON object from a response body, or null if there is none
     */
    public static function parse(string $body): ?array
    {
        $response = json_decode($body, true);
        $data = json_decode($response['choices'][0]['message']['content'] ?? '', true);
        return is_array($data) ? $data : null;
    }

    /**
     * Ask for a JSON object. Returns null and logs the reason when it fails.
     */
    public function json(string $systemPrompt, string $userPrompt, int $maxTokens): ?array
    {
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . ($_SERVER['TINY_OPENAI_API_KEY'] ?? ''),
            ],
            CURLOPT_POSTFIELDS => json_encode(self::payload($systemPrompt, $userPrompt, $maxTokens)),
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $ch = null;

        $data = is_string($body) ? self::parse($body) : null;
        if ($data === null) {
            $reason = $curlError ?: substr((string)$body, 0, 500);
            error_log("OpenAI request failed (HTTP {$status}): {$reason}");
        }
        return $data;
    }
}
