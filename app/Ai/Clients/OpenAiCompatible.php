<?php

namespace App\Ai\Clients;

use App\Ai\AiRequest;
use App\Ai\AiResult;
use App\Ai\ProviderFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Any service with an OpenAI-compatible address: Gemini, Groq, OpenRouter, Mistral, OpenAI and many more. */
class OpenAiCompatible implements Client
{
    public function generate(AiRequest $request, string $name, array $config): AiResult
    {
        // Few services support strict schemas, so the schema goes into the prompt and the answer is checked here.
        $body = ['model' => $config['model'], 'messages' => [
            ['role' => 'system', 'content' => $request->system."\n\nAnswer with one JSON object and nothing else. It must match this JSON schema:\n".json_encode($request->schema, JSON_UNESCAPED_SLASHES)],
            ['role' => 'user', 'content' => $request->prompt],
        ]];
        $response = $this->post($config, $body + ['response_format' => ['type' => 'json_object']]);
        if ($response->status() === 400 && str_contains($response->body(), 'response_format')) {
            $response = $this->post($config, $body); // Some models do not know JSON mode.
        }
        if (! $response->successful()) {
            throw self::failure($response);
        }
        $text = (string) $response->json('choices.0.message.content');
        // Thinking models may put their reasoning or a code fence around the object.
        $text = preg_replace('#<think>.*?</think>#s', '', $text);
        $start = strpos($text, '{');
        $data = $start === false ? null : json_decode(substr($text, $start, strrpos($text, '}') - $start + 1), true);
        if (! is_array($data) || ! Schema::matches($data, $request->schema)) {
            throw new ProviderFailure('The answer did not have the requested form.', 'answer');
        }
        [$in, $out] = [(int) $response->json('usage.prompt_tokens'), (int) $response->json('usage.completion_tokens')];

        return new AiResult($data, $name, $config['model'], $in, $out, ($in * ($config['price_in'] ?? 0) + $out * ($config['price_out'] ?? 0)) / 1_000_000);
    }

    /** @return list<string> Model names the key may use */
    public function models(array $config): array
    {
        try {
            $response = self::http($config, 20)->get(rtrim($config['url'], '/').'/models');
        } catch (ConnectionException) {
            throw new ProviderFailure('The address did not answer.', 'outage');
        }
        if (! $response->successful()) {
            throw self::failure($response);
        }

        return collect($response->json('data') ?? $response->json('models') ?? [])->map(fn ($m) => preg_replace('#^models/#', '', $m['id'] ?? $m['name'] ?? ''))->filter()->sort()->values()->all();
    }

    private function post(array $config, array $body): Response
    {
        try {
            return self::http($config, 120)->post(rtrim($config['url'], '/').'/chat/completions', $body);
        } catch (ConnectionException) {
            throw new ProviderFailure('The service did not answer in time.', 'outage');
        }
    }

    public static function http(array $config, int $timeout): PendingRequest
    {
        return Http::withToken($config['key'])->timeout($timeout)->connectTimeout(8)->acceptJson()->withoutRedirecting();
    }

    public static function failure(Response $response): ProviderFailure
    {
        $error = $response->json('error') ?? $response->json('0.error') ?? $response->json('errors.0') ?? $response->json('message');
        $detail = is_array($error) ? implode(' ', array_filter([$error['code'] ?? null, $error['type'] ?? null, $error['message'] ?? null], 'is_scalar')) : (string) $error;
        $wait = $response->header('Retry-After');

        return ProviderFailure::fromStatus($response->status(), $detail, is_numeric($wait) ? (int) $wait : null);
    }
}
