<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    protected ?string $apiKey;

    protected string $model;

    public function __construct()
    {
        $this->apiKey = config('services.gemini.api_key');
        $this->model = config('services.gemini.model', 'gemini-3.8-flash');
    }

    public function isConfigured(): bool
    {
        return ! empty($this->apiKey) && $this->apiKey !== 'null';
    }

    /**
     * Ask Gemini a question with contextual workspace data.
     */
    public function ask(string $prompt, string $systemContext = '', bool $replaceSystemPrompt = false): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent";

            $systemInstruction = $replaceSystemPrompt
                ? $systemContext
                : config('juju_persona.system_prompt')
                    ."\n\nWORKSPACE CONTEXT & ACTIVE MEMORY:\n"
                    .$systemContext;

            $payload = [
                'system_instruction' => [
                    'parts' => [
                        ['text' => $systemInstruction],
                    ],
                ],
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.55,
                    'maxOutputTokens' => 800,
                ],
            ];

            $response = Http::timeout(12)
                ->withHeaders([
                    'x-goog-api-key' => $this->apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $payload);

            if ($response->successful()) {
                $candidate = $response->json('candidates.0.content.parts.0.text');
                if (! empty($candidate)) {
                    return trim($candidate);
                }
            } else {
                Log::warning('Gemini API generateContent failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                // Try interactions endpoint if generateContent failed (preserving system instruction)
                $interactionsUrl = 'https://generativelanguage.googleapis.com/v1beta/interactions';
                $interactRes = Http::timeout(12)
                    ->withHeaders([
                        'x-goog-api-key' => $this->apiKey,
                        'Content-Type' => 'application/json',
                    ])
                    ->post($interactionsUrl, [
                        'model' => $this->model,
                        'system_instruction' => $systemInstruction,
                        'input' => $prompt,
                    ]);

                if ($interactRes->successful()) {
                    $outputText = $interactRes->json('outputText') ?? $interactRes->json('interaction.outputText');
                    if (! empty($outputText)) {
                        return trim($outputText);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('GeminiService exception', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Generate structured JSON using Gemini with high-availability fallback.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    public function generateJson(string $prompt, string $systemInstruction, array $config = []): ?array
    {
        // 1. Primary AI Provider: Google Gemini
        if ($this->isConfigured()) {
            try {
                $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent";

                $payload = [
                    'system_instruction' => [
                        'parts' => [
                            ['text' => $systemInstruction],
                        ],
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                ['text' => $prompt],
                            ],
                        ],
                    ],
                    'generationConfig' => array_merge([
                        'temperature' => 0.1,
                        'maxOutputTokens' => 2048,
                        'response_mime_type' => 'application/json',
                    ], $config),
                ];

                $response = Http::timeout(5)
                    ->withHeaders([
                        'x-goog-api-key' => $this->apiKey,
                        'Content-Type' => 'application/json',
                    ])
                    ->post($endpoint, $payload);

                if ($response->successful()) {
                    $text = $response->json('candidates.0.content.parts.0.text');
                    if (! empty($text)) {
                        $parsed = $this->parseJsonString($text);
                        if ($parsed !== null) {
                            return $parsed;
                        }
                    }
                } else {
                    Log::warning('Gemini generateJson returned non-200; falling back to alternative provider if available.', [
                        'status' => $response->status(),
                        'message' => $response->json('error.message'),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('Gemini generateJson exception; falling back', ['error' => $e->getMessage()]);
            }
        }

        // 2. High-availability Fallback: Groq (openai/gpt-oss-120b)
        $groqKey = config('services.groq.api_key');
        if (! empty($groqKey) && $groqKey !== 'null') {
            try {
                $groqModel = config('services.groq.model', 'openai/gpt-oss-120b');
                $groqResponse = Http::timeout(15)
                    ->withHeaders([
                        'Authorization' => "Bearer {$groqKey}",
                        'Content-Type' => 'application/json',
                    ])
                    ->post('https://api.groq.com/openai/v1/chat/completions', [
                        'model' => $groqModel,
                        'messages' => [
                            ['role' => 'system', 'content' => $systemInstruction],
                            ['role' => 'user', 'content' => $prompt],
                        ],
                        'response_format' => ['type' => 'json_object'],
                        'temperature' => 0.1,
                    ]);

                if ($groqResponse->successful()) {
                    $content = $groqResponse->json('choices.0.message.content');
                    if (! empty($content)) {
                        $parsed = $this->parseJsonString($content);
                        if ($parsed !== null) {
                            return $parsed;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Groq fallback generateJson exception', ['error' => $e->getMessage()]);
            }
        }

        return null;
    }

    private function parseJsonString(string $text): ?array
    {
        $clean = trim($text);
        if (str_starts_with($clean, '```json')) {
            $clean = substr($clean, 7);
        } elseif (str_starts_with($clean, '```')) {
            $clean = substr($clean, 3);
        }
        if (str_ends_with($clean, '```')) {
            $clean = substr($clean, 0, -3);
        }
        $clean = trim($clean);

        $decoded = json_decode($clean, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Check connection to Google Gemini API and return diagnostic details.
     */
    public function checkConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'configured' => false,
                'connected' => false,
                'status' => 'not_configured',
                'message' => 'Gemini API key is not configured in backend environment.',
                'model' => $this->model,
            ];
        }

        try {
            $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models';

            $response = Http::timeout(5)
                ->withHeaders([
                    'x-goog-api-key' => $this->apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->get($endpoint);

            if ($response->successful()) {
                return [
                    'configured' => true,
                    'connected' => true,
                    'status' => 'connected',
                    'message' => 'Gemini AI Model is active and responding successfully.',
                    'model' => $this->model,
                    'api_status' => $response->status(),
                ];
            }

            return [
                'configured' => true,
                'connected' => false,
                'status' => 'auth_failed',
                'message' => 'Google Gemini returned: '.$response->status().' ('.($response->json('error.message') ?? 'Authentication failed').')',
                'model' => $this->model,
                'error_detail' => $response->json('error.details.0.reason') ?? $response->json('error.status'),
            ];
        } catch (\Throwable $e) {
            return [
                'configured' => true,
                'connected' => false,
                'status' => 'error',
                'message' => $e->getMessage(),
                'model' => $this->model,
            ];
        }
    }
}
