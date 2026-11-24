<?php

namespace App\Services\AiReports\Ai;

use App\Services\AiReports\Ai\Contracts\AiCompletion;
use App\Services\AiReports\Ai\Contracts\AiProvider;
use App\Services\AiReports\Ai\Contracts\AiRequest;
use App\Services\AiReports\Ai\Exceptions\AiProviderConfigurationException;
use App\Services\AiReports\Ai\Exceptions\AiProviderException;
use Illuminate\Http\Client\Factory as HttpClient;

/**
 * OpenAI-compatible HTTP provider (chat/completions).
 *
 * Backed by the configured AI_ENDPOINT/AI_API_KEY. Responses must already be
 * plain JSON content (no JSON-mode code fences); the schema validator is the
 * single source of truth regardless.
 */
final class HttpAiProvider implements AiProvider
{
    public function __construct(private readonly HttpClient $http) {}

    public function name(): string
    {
        return (string) config('ai_reports.ai.provider', 'openai');
    }

    public function complete(string $system, string $user, AiRequest $request): AiCompletion
    {
        $endpoint = rtrim((string) config('ai_reports.ai.http.endpoint'), '/');

        if ($endpoint === '') {
            throw new AiProviderConfigurationException('AI provider endpoint is not configured (ai_reports.ai.http.endpoint).');
        }

        $apiKey = (string) config('ai_reports.ai.http.api_key', '');
        $token = (string) config('ai_reports.ai.http.token', '');

        if (str_contains($endpoint, 'openai') && $apiKey === '') {
            throw new AiProviderConfigurationException('An API key is required for the configured OpenAI-compatible endpoint.');
        }

        $isGoogleEndpoint = str_contains($endpoint, 'generativelanguage')
            || str_contains($endpoint, 'googleapis');

        // Only use Gemini fallback model names when the endpoint actually
        // belongs to Google. Sending them to Groq/OpenAI produced misleading
        // "model does not exist" errors that masked the configured model.
        $candidateModels = $isGoogleEndpoint
            ? array_values(array_unique(array_filter([
                $request->model,
                'gemini-3.5-flash-lite',
                'gemini-3.1-flash-lite',
                'gemini-2.5-flash-lite',
                'gemini-flash-lite-latest',
            ])))
            : array_values(array_unique(array_filter([$request->model])));

        $lastException = null;

        foreach ($candidateModels as $model) {
            $payload = [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                'temperature' => $request->temperature,
                'max_tokens' => $request->maxTokens,
            ];

            if ($request->expectJson) {
                $payload['response_format'] = ['type' => 'json_object'];
            }

            try {
                $response = $this->http->acceptJson()
                    ->when($token !== '', fn ($client) => $client->withToken($token))
                    ->when($apiKey !== '', fn ($client) => $client->withToken($apiKey))
                    ->timeout((int) config('ai_reports.ai.http.timeout', 60))
                    ->post($endpoint, $payload);

                // Some providers/models do not implement JSON mode. Retry the
                // same model without response_format before giving up.
                if ($request->expectJson
                    && $response->status() === 400
                    && str_contains(strtolower($response->body()), 'response_format')) {
                    unset($payload['response_format']);
                    $response = $this->http->acceptJson()
                        ->when($token !== '', fn ($client) => $client->withToken($token))
                        ->when($apiKey !== '', fn ($client) => $client->withToken($apiKey))
                        ->timeout((int) config('ai_reports.ai.http.timeout', 60))
                        ->post($endpoint, $payload);
                }

                if ($response->successful()) {
                    $decoded = $response->json();
                    $content = data_get($decoded, 'choices.0.message.content');

                    if (is_string($content) && trim($content) !== '') {
                        $cleanContent = trim($content);
                        if ($request->expectJson && preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $cleanContent, $matches)) {
                            $cleanContent = trim($matches[1]);
                        }

                        return new AiCompletion(
                            text: $cleanContent,
                            provider: $this->name(),
                            model: $model,
                            metadata: ['status' => $response->status()],
                        );
                    }
                }

                // If 429 quota or 503 spike, try next candidate model
                if ($response->status() === 429 || $response->status() === 503) {
                    $lastException = new AiProviderException('AI provider rate limit for '.$model.': '.substr($response->body(), 0, 300));
                    continue;
                }

                throw new AiProviderException('AI provider returned HTTP '.$response->status().': '.substr($response->body(), 0, 300));
            } catch (AiProviderException $e) {
                $lastException = $e;
            } catch (\Throwable $e) {
                $lastException = new AiProviderException('AI provider request failed: '.$e->getMessage(), 0, $e);
            }
        }

        throw $lastException ?? new AiProviderException('AI provider returned an empty completion.');
    }
}
