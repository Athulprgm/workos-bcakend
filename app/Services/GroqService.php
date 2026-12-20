<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GroqService
{
    protected ?string $apiKey;

    protected string $model;

    public function __construct()
    {
        $this->apiKey = config('services.groq.api_key');
        $this->model = config('services.groq.model', 'openai/gpt-oss-120b');
    }

    public function isConfigured(): bool
    {
        return ! empty($this->apiKey) && $this->apiKey !== 'null';
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Ask Groq a question with contextual workspace data.
     */
    public function ask(string $prompt, string $systemContext = '', bool $replaceSystemPrompt = false): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $systemInstruction = $replaceSystemPrompt
                ? $systemContext
                : config('juju_persona.system_prompt')
                    ."\n\nWORKSPACE CONTEXT & ACTIVE MEMORY:\n"
                    .$systemContext;

            $response = Http::timeout(15)
                ->withHeaders([
                    'Authorization' => "Bearer {$this->apiKey}",
                    'Content-Type' => 'application/json',
                ])
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemInstruction],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    'temperature' => 0.55,
                    'max_tokens' => 800,
                ]);

            if ($response->successful()) {
                $content = $response->json('choices.0.message.content');
                if (! empty($content)) {
                    return trim($content);
                }
            } else {
                Log::warning('Groq API chat completion failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('GroqService exception', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Check connection to Groq API and return diagnostic details.
     */
    public function checkConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'configured' => false,
                'connected' => false,
                'provider' => 'groq',
                'status' => 'not_configured',
                'message' => 'Groq API key is not configured in environment.',
                'model' => $this->model,
            ];
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders([
                    'Authorization' => "Bearer {$this->apiKey}",
                ])
                ->get('https://api.groq.com/openai/v1/models');

            if ($response->successful()) {
                return [
                    'configured' => true,
                    'connected' => true,
                    'provider' => 'groq',
                    'status' => 'connected',
                    'message' => "Groq AI LPU Engine ({$this->model}) is active and responding.",
                    'model' => $this->model,
                    'api_status' => $response->status(),
                ];
            }

            return [
                'configured' => true,
                'connected' => false,
                'provider' => 'groq',
                'status' => 'auth_failed',
                'message' => 'Groq API returned: '.$response->status().' ('.($response->json('error.message') ?? 'Error').')',
                'model' => $this->model,
            ];
        } catch (\Throwable $e) {
            return [
                'configured' => true,
                'connected' => false,
                'provider' => 'groq',
                'status' => 'error',
                'message' => $e->getMessage(),
                'model' => $this->model,
            ];
        }
    }
}
