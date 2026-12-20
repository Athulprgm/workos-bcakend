<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OllamaService
{
    protected ?string $apiKey;

    protected string $model;

    protected string $baseUrl;

    public function __construct()
    {
        $this->apiKey = config('services.ollama.api_key');
        $this->model = config('services.ollama.model', 'gpt-oss:120b');
        $this->baseUrl = rtrim(config('services.ollama.base_url') ?: 'https://ollama.com', '/');
    }

    public function isConfigured(): bool
    {
        // An explicit base URL (local or self-hosted Ollama) needs no API key;
        // Ollama Cloud requires OLLAMA_API_KEY.
        return (! empty($this->apiKey) && $this->apiKey !== 'null')
            || ! empty(config('services.ollama.base_url'));
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Ask Ollama a question with contextual workspace data.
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

            $payload = [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemInstruction],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'stream' => false,
                'options' => [
                    'temperature' => 0.55,
                ],
            ];

            $request = Http::timeout(15)
                ->withHeaders(['Content-Type' => 'application/json']);

            if (! empty($this->apiKey) && $this->apiKey !== 'null') {
                $request = $request->withToken($this->apiKey);
            }

            $response = $request->post("{$this->baseUrl}/api/chat", $payload);

            if ($response->successful()) {
                $content = $response->json('message.content');
                if (! empty($content)) {
                    return trim($content);
                }
            } else {
                Log::warning('Ollama API chat failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('OllamaService exception', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Check connection to the Ollama API and return diagnostic details.
     */
    public function checkConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'configured' => false,
                'connected' => false,
                'provider' => 'ollama',
                'status' => 'not_configured',
                'message' => 'Ollama API key or base URL is not configured in environment.',
                'model' => $this->model,
            ];
        }

        try {
            $request = Http::timeout(5);

            if (! empty($this->apiKey) && $this->apiKey !== 'null') {
                $request = $request->withToken($this->apiKey);
            }

            $response = $request->get("{$this->baseUrl}/api/tags");

            if ($response->successful()) {
                return [
                    'configured' => true,
                    'connected' => true,
                    'provider' => 'ollama',
                    'status' => 'connected',
                    'message' => "Ollama ({$this->model}) is active and responding.",
                    'model' => $this->model,
                    'api_status' => $response->status(),
                ];
            }

            return [
                'configured' => true,
                'connected' => false,
                'provider' => 'ollama',
                'status' => 'auth_failed',
                'message' => 'Ollama API returned: '.$response->status().' ('.($response->json('error') ?? 'Error').')',
                'model' => $this->model,
            ];
        } catch (\Throwable $e) {
            return [
                'configured' => true,
                'connected' => false,
                'provider' => 'ollama',
                'status' => 'error',
                'message' => $e->getMessage(),
                'model' => $this->model,
            ];
        }
    }
}
